<?php

namespace Modules\Reconciliation\Services;

use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ReimbursementPayment;
use App\Models\Supplier;
use App\Services\FiscalYearService;
use App\Services\IfrsPosting;
use App\Services\OpeningBalances;
use Carbon\Carbon;
use IFRS\Models\Account;
use IFRS\Models\Balance;
use IFRS\Models\Ledger;
use IFRS\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Reconciliation\Models\BankStatement;
use Modules\Reconciliation\Models\BankTransaction;
use Modules\Reconciliation\Models\ReconciliationCounterpartyRule;
use Modules\Reconciliation\Models\ReconciliationHistory;

/**
 * Bank reconciliation against the Wise statement import: the CSV
 * import (both Wise layouts; MT940 and camt.053 files are parsed by
 * the statement parsers and enter through StatementImportService),
 * the auto-matcher — a strict pass
 * pairing bank lines with unreconciled bank-account ledger movements
 * by reference/amount/date inside the tolerances, then a learned
 * pass using the counterparty rules an earlier match taught — the
 * unreconciled-movements panel (the book side: ledger movements no
 * matched line accounts for), the bank-vs-books cash check (the
 * gap between the feed's implied balance — anchored on a stored
 * statement balance when the import carried one, else the running
 * sum of imported lines — and the ledger's bank accounts, with its
 * components), and the maintenance actions
 * (ignore and restore, manual match and unmatch, each
 * history-logged). Creating what a line pays for happens on the
 * Match screen, never automatically — the auto-create service
 * methods were retired Sep 2026 per maintainer decision. The import
 * stores debits negative; every amount comparison or categorisation
 * works in magnitudes, and source ids are canonicalised
 * (CARD_TRANSACTION-<n> to CARD-<n>) so the same movement dedupes
 * across Wise's CSV and statement downloads.
 */
class ReconciliationService
{
    // Matching tolerances
    private const AMOUNT_TOLERANCE = 0.01; // $0.01 tolerance for amount matching

    private const DATE_TOLERANCE_DAYS = 3; // 3 days tolerance for date matching

    /**
     * Display labels for the IFRS transaction types that can post bank
     * movements outside the payment tiers (journals, bills, ...).
     */
    private const IFRS_TRANSACTION_LABELS = [
        Transaction::CS => 'Cash sale',
        Transaction::IN => 'Client invoice',
        Transaction::CN => 'Credit note',
        Transaction::RC => 'Client receipt',
        Transaction::CP => 'Cash purchase',
        Transaction::BL => 'Supplier bill',
        Transaction::DN => 'Debit note',
        Transaction::PY => 'Supplier payment',
        Transaction::CE => 'Contra entry',
        Transaction::JN => 'Journal entry',
    ];

    /**
     * Reason code of the most recent manualOverrideLink() refusal
     * (null after a success): invalid_type, not_found,
     * bank_line_matched or target_reconciled. The controller maps the
     * code to a translated message, so the screen can say why a match
     * was refused instead of guessing.
     */
    public ?string $lastLinkError = null;

    /**
     * With lastLinkError = target_reconciled: the id of the bank line
     * that already reconciled the target — the message names it so the
     * "cannot be found" mystery of Dec 2026 (a payment hidden behind
     * its own earlier match) cannot recur silently.
     */
    public ?int $lastLinkClaimBankLineId = null;

    /**
     * Import a bank statement CSV export (Wise). Two layouts are
     * recognised: the current transaction-history.csv download
     * (ID, Status, Direction, Source/Target name & amount ...) and the
     * older statement export (TransferWise ID, Date, Amount ...).
     *
     * Rows already imported (same source + source_id) are skipped, as
     * are rows that are not completed movements (e.g. REFUNDED card
     * authorisations with zero amounts).
     *
     * @return array{imported: int, skipped: int, errors: string[]}|array{error: string}
     */
    public function importFromCsv(string $filePath): array
    {
        if (! is_file($filePath)) {
            return ['error' => 'Cannot open file'];
        }

        $handle = fopen($filePath, 'r');
        if (! $handle) {
            return ['error' => 'Cannot open file'];
        }

        $headers = fgetcsv($handle) ?: [];
        $map = [];
        foreach ($headers as $index => $header) {
            $map[strtolower(trim((string) $header))] = $index;
        }
        // First non-empty value among the named columns.
        $get = function (array $row, string ...$names) use ($map): ?string {
            foreach ($names as $name) {
                $index = $map[strtolower($name)] ?? null;
                if ($index !== null && isset($row[$index]) && trim((string) $row[$index]) !== '') {
                    return trim((string) $row[$index]);
                }
            }

            return null;
        };

        $normalized = array_keys($map);
        if (in_array('direction', $normalized) && in_array('source amount (after fees)', $normalized)) {
            $importRow = fn (array $row, int $watermark) => $this->importHistoryRow($row, $get, $watermark);
        } elseif (in_array('transferwise id', $normalized)) {
            $importRow = fn (array $row, int $watermark) => $this->importStatementRow($row, $get, $watermark);
        } else {
            fclose($handle);

            return ['error' => 'Unrecognised statement format — export the transactions CSV from Wise (transaction-history.csv) and try again.'];
        }

        $imported = 0;
        $skipped = 0;
        $errors = [];

        // High-water mark for the card restatement guard (see
        // BankTransaction::findCardDuplicate): only rows predating
        // this import may be matched, so a CSV holding two genuine
        // same-day same-amount spends imports both.
        $watermark = (int) BankTransaction::query()->max('id');

        while (($row = fgetcsv($handle)) !== false) {
            if (empty(array_filter($row))) {
                continue;
            }

            try {
                [$transaction, $created] = $importRow($row, $watermark);
                $created ? $imported++ : $skipped++;
            } catch (\InvalidArgumentException $e) {
                $skipped++;
                $errors[] = $e->getMessage();
            } catch (\Exception $e) {
                $skipped++;
                $errors[] = 'Row '.($imported + $skipped).': '.$e->getMessage();
            }
        }

        fclose($handle);

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'errors' => $errors,
        ];
    }

    /**
     * Current Wise download: transaction-history.csv. Direction IN
     * means money landed in the account (the target amount is the
     * movement); OUT means it left (the source amount, which is the AUD
     * figure even when the card spend targeted another currency).
     *
     * @return array{0: BankTransaction, 1: bool} the transaction and whether it was created
     */
    private function importHistoryRow(array $row, callable $get, int $watermark): array
    {
        $sourceId = $get($row, 'ID');
        $status = strtoupper($get($row, 'Status') ?? '');
        $direction = strtoupper($get($row, 'Direction') ?? '');

        if (! $sourceId) {
            throw new \InvalidArgumentException('Row without an ID');
        }
        $isCard = str_starts_with($sourceId, 'CARD_TRANSACTION');
        $sourceId = BankTransaction::canonicalSourceId($sourceId);
        if ($status !== 'COMPLETED') {
            throw new \InvalidArgumentException("{$sourceId}: skipped (status {$status})");
        }
        if (! in_array($direction, ['IN', 'OUT'], true)) {
            throw new \InvalidArgumentException("{$sourceId}: skipped (unknown direction)");
        }

        $amount = $direction === 'IN'
            ? $this->csvNumber($get($row, 'Target amount (after fees)'))
            : $this->csvNumber($get($row, 'Source amount (after fees)'));
        if (abs($amount) < 0.005) {
            throw new \InvalidArgumentException("{$sourceId}: skipped (zero amount)");
        }

        $existing = BankTransaction::where('source', BankTransaction::SOURCE_WISE)
            ->where('source_id', $sourceId)
            ->first();
        if ($existing) {
            return [$existing, false];
        }

        $currency = $direction === 'IN'
            ? ($get($row, 'Target currency') ?? 'AUD')
            : ($get($row, 'Source currency') ?? 'AUD');

        $transactionDate = $this->csvTimestamp($get($row, 'Finished on', 'Created on'));
        $type = $direction === 'IN' ? BankTransaction::TYPE_CREDIT : BankTransaction::TYPE_DEBIT;

        // A card spend restated by a statement import (or vice versa)
        // carries a re-prefixed id and different prose — the movement
        // itself is the only identity left (see findCardDuplicate).
        if ($isCard && $transactionDate !== null) {
            $duplicate = BankTransaction::findCardDuplicate(
                $sourceId,
                BankTransaction::SOURCE_WISE,
                $transactionDate,
                $direction === 'IN' ? abs($amount) : -abs($amount),
                $currency,
                $type,
                $watermark,
            );
            if ($duplicate !== null) {
                throw new \InvalidArgumentException(__('reconciliation.import.duplicate_card', [
                    'source_id' => $sourceId,
                    'id' => $duplicate->id,
                ]));
            }
        }

        $reference = $get($row, 'Reference');
        if ($reference !== null && strcasecmp($reference, 'NOTPROVIDED') === 0) {
            $reference = null;
        }

        $sourceName = $get($row, 'Source name');
        $targetName = $get($row, 'Target name');
        $category = $get($row, 'Category');

        if ($direction === 'IN') {
            $description = 'Money in from '.($sourceName ?? 'unknown source')
                .($reference !== null ? " — reference {$reference}" : '');

            return [BankTransaction::create([
                'source' => BankTransaction::SOURCE_WISE,
                'source_id' => $sourceId,
                'reference' => $reference,
                'description' => $description,
                'amount' => abs($amount),
                'currency' => $currency,
                'type' => $type,
                'transaction_date' => $transactionDate,
                'created_at_source' => $this->csvTimestamp($get($row, 'Created on')),
                'merchant_name' => $sourceName,
                'payer_name' => $sourceName,
                'payee_name' => null,
                'status' => BankTransaction::STATUS_PENDING,
            ]), true];
        }

        $description = ($isCard ? 'Card payment to ' : 'Payment to ')
            .($targetName ?? 'unknown payee')
            .($category !== null && strcasecmp($category, 'Money added') !== 0 ? " — {$category}" : '');

        return [BankTransaction::create([
            'source' => BankTransaction::SOURCE_WISE,
            'source_id' => $sourceId,
            'reference' => $reference,
            'description' => $description,
            'amount' => -abs($amount),
            'currency' => $currency,
            'type' => $type,
            'transaction_date' => $transactionDate,
            'created_at_source' => $this->csvTimestamp($get($row, 'Created on')),
            'merchant_name' => $targetName,
            'payer_name' => null,
            'payee_name' => $targetName,
            'status' => BankTransaction::STATUS_PENDING,
        ]), true];
    }

    /**
     * Older Wise statement export: TransferWise ID, Date, Amount,
     * Currency, Description, Payment Reference, Payer/Payee Name,
     * Transaction Type, ...
     *
     * @return array{0: BankTransaction, 1: bool} the transaction and whether it was created
     */
    private function importStatementRow(array $row, callable $get, int $watermark): array
    {
        $sourceId = $get($row, 'TransferWise ID');
        $sourceId = $sourceId !== null ? BankTransaction::canonicalSourceId($sourceId) : null;
        $date = $get($row, 'Date');
        $amount = $this->csvNumber($get($row, 'Amount'));
        $currency = $get($row, 'Currency') ?? 'AUD';
        $description = $get($row, 'Description') ?? '';
        $reference = $get($row, 'Payment Reference') ?? '';
        $type = strtoupper($get($row, 'Transaction Type') ?? 'DEBIT');
        $payerName = $get($row, 'Payer Name');
        $payeeName = $get($row, 'Payee Name');
        $merchant = $payerName ?? $payeeName;

        if (empty($sourceId) && empty($date)) {
            throw new \InvalidArgumentException('Empty row');
        }

        // Debits are stored negative, credits positive.
        if ($type === BankTransaction::TYPE_DEBIT && $amount > 0) {
            $amount = -$amount;
        }

        $transactionDate = null;
        if ($date) {
            try {
                $transactionDate = Carbon::createFromFormat('d-m-Y', $date)
                    ?? Carbon::parse($date);
            } catch (\Exception) {
                $transactionDate = Carbon::parse($date);
            }
        }

        // Fall back to a reference embedded in the description
        // ("Received money from X with reference Y").
        if (empty($reference) && ! empty($description)) {
            if (preg_match('/reference\s+(\S+)/i', $description, $matches)) {
                $reference = $matches[1];
            }
        }

        $existing = BankTransaction::where('source', BankTransaction::SOURCE_WISE)
            ->where('source_id', trim((string) $sourceId))
            ->first();
        if ($existing) {
            return [$existing, false];
        }

        // The card restatement guard (see findCardDuplicate) — the same
        // movement an overlapping statement import already brought in
        // under a re-prefixed id.
        if ($sourceId !== null && $transactionDate !== null) {
            $duplicate = BankTransaction::findCardDuplicate(
                trim((string) $sourceId),
                BankTransaction::SOURCE_WISE,
                $transactionDate,
                (float) $amount,
                $currency,
                $type,
                $watermark,
            );
            if ($duplicate !== null) {
                throw new \InvalidArgumentException(__('reconciliation.import.duplicate_card', [
                    'source_id' => trim((string) $sourceId),
                    'id' => $duplicate->id,
                ]));
            }
        }

        return [BankTransaction::create([
            'source' => BankTransaction::SOURCE_WISE,
            'source_id' => ! empty($sourceId) ? $sourceId : 'CSV-'.uniqid(),
            'reference' => $reference ?: null,
            'description' => $description,
            'amount' => $amount,
            'currency' => $currency,
            'type' => $type,
            'transaction_date' => $transactionDate,
            'created_at_source' => $transactionDate,
            'merchant_name' => $merchant,
            'payer_name' => $payerName,
            'payee_name' => $payeeName,
            'status' => BankTransaction::STATUS_PENDING,
        ]), true];
    }

    private function csvNumber(?string $value): float
    {
        return (float) str_replace(',', '', $value ?? '0');
    }

    private function csvTimestamp(?string $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        return Carbon::parse($value);
    }

    /**
     * Get unmatched transactions
     */
    public function getUnmatchedTransactions(): Collection
    {
        return BankTransaction::pending()
            ->orderBy('transaction_date', 'desc')
            ->get();
    }

    /**
     * Get reconciliation statistics
     */
    public function getStatistics(): array
    {
        return [
            'total' => BankTransaction::count(),
            'pending' => BankTransaction::pending()->count(),
            'matched' => BankTransaction::matched()->count(),
            'ignored' => BankTransaction::where('status', BankTransaction::STATUS_IGNORED)->count(),
        ];
    }

    /**
     * The reverse view of the pending bank lines: ledger movements on a
     * bank account that no matched bank line accounts for — money the
     * books say moved through the bank but the statement import never
     * confirmed. Each row is one IFRS transaction's net movement on one
     * bank account (debits money in, credits money out), traced back to
     * the payment that posted it — client payment, supplier payment or
     * employee reimbursement — or labelled by its IFRS transaction type
     * when it came from a journal entry or another direct posting.
     *
     * A movement is reconciled when a matched bank line links to its
     * payment, or (for direct postings) to either leg of its ledger
     * transaction. A posting and its reversal share the transaction
     * reference (the payment number; the -REV suffix reversal flows
     * append is stripped for the pairing), so once both are
     * unreconciled they net to zero on the bank account and drop out
     * together — only book entries with a bank impact remain. Only
     * movements inside the
     * open financial year are listed; closed years are history.
     * Payment tiers whose table is unavailable (migration pending)
     * degrade individually — their movements still list, labelled by
     * the IFRS transaction type — so the panel never shows a false
     * "everything reconciled". Like the manual-match ledger tier, the
     * whole view degrades to an empty list rather than failing the
     * screen when the IFRS entity scope cannot resolve.
     *
     * @return Collection<int, array{
     *     date: Carbon, account: string, amount: float, origin: string,
     *     reference: mixed, counterparty: mixed, description: mixed,
     *     ledger_id: int, transaction_id: int,
     *     source_type: string|null, source_id: int|null,
     * }>
     */
    public function getUnreconciledBankMovements(): Collection
    {
        try {
            $bankAccounts = Account::where('account_type', Account::BANK)->get(['id', 'name']);
            if ($bankAccounts->isEmpty()) {
                return collect();
            }
            $accountNames = $bankAccounts->pluck('name', 'id');

            // Book-side reconciliation works the open financial year only
            // (July–June, or the admin's pinned year): earlier years are
            // closed history, so their movements never belong on this
            // panel. Without a resolvable entity there is no year to
            // bound, and the panel shows everything rather than nothing.
            $fiscalYear = app(FiscalYearService::class);
            $entity = IfrsPosting::resolveEntity();
            $bounds = $entity
                ? $fiscalYear->bounds($entity, $fiscalYear->currentYear($entity))
                : null;

            $movements = DB::table((new Ledger)->getTable())
                ->whereIn('post_account', $bankAccounts->pluck('id'))
                ->whereNull('deleted_at')
                // periodEnd lands on the FY's final day at midnight;
                // widen to end-of-day so same-day postings stay inside.
                ->when($bounds !== null, fn ($query) => $query
                    ->where('posting_date', '>=', $bounds['start'])
                    ->where('posting_date', '<=', $bounds['end']->copy()->endOfDay()))
                ->groupBy('transaction_id', 'post_account')
                ->selectRaw('transaction_id, post_account, MIN(id) as ledger_id, SUM(CASE WHEN entry_type = ? THEN amount ELSE -amount END) as amount', [Balance::DEBIT])
                ->get();

            if ($movements->isEmpty()) {
                return collect();
            }

            $transactionIds = $movements->pluck('transaction_id')->unique()->values();
            $transactions = DB::table((new Transaction)->getTable())
                ->whereIn('id', $transactionIds)
                ->get(['id', 'transaction_date', 'transaction_no', 'transaction_type', 'reference', 'narration'])
                ->keyBy('id');

            // What the matched bank lines have already reconciled, as a
            // set of IFRS transaction ids: the transaction a matched
            // payment posted, or — for a direct 'ledger' link — the
            // transaction of whichever ledger row was linked (either
            // leg counts). Transfer journals (the XFER references
            // BankTransferService posts) are the exception: they carry
            // one bank leg per side's feed line, so they reconcile
            // leg-by-leg — the linked leg only — leaving the other
            // side's leg listed for its own bank line to claim.
            $matched = BankTransaction::matched()
                ->whereNotNull('matched_transaction_type')
                ->get(['matched_transaction_type', 'matched_transaction_id'])
                ->groupBy('matched_transaction_type')
                ->map(fn ($rows) => $rows->pluck('matched_transaction_id')->filter());

            $ledgerLinkedTransactionIds = DB::table((new Ledger)->getTable())
                ->whereIn('id', $matched->get('ledger', collect()))
                ->pluck('transaction_id');

            $transferTransactionIds = DB::table((new Transaction)->getTable())
                ->whereIn('id', $ledgerLinkedTransactionIds)
                ->whereNotNull('reference')
                ->where('reference', 'like', 'XFER-%')
                ->pluck('id');

            $reconciledTransactionIds = $ledgerLinkedTransactionIds
                ->diff($transferTransactionIds)
                ->merge($this->tierOrEmpty(fn () => Payment::whereIn('id', $matched->get('payment', collect()))->pluck('ifrs_receipt_id')))
                ->merge($this->tierOrEmpty(fn () => BillPayment::whereIn('id', $matched->get('bill_payment', collect()))->pluck('ifrs_payment_id')))
                ->merge($this->tierOrEmpty(fn () => ReimbursementPayment::whereIn('id', $matched->get('reimbursement_payment', collect()))->pluck('ifrs_transaction_id')))
                ->filter()
                ->unique();

            // Which ERP payment posted each transaction, for the label and
            // the counterparty column.
            $payments = $this->tierOrEmpty(fn () => Payment::whereIn('ifrs_receipt_id', $transactionIds)
                ->with('client:id,name')
                ->get()
                ->keyBy('ifrs_receipt_id'));
            $billPayments = $this->tierOrEmpty(fn () => BillPayment::whereIn('ifrs_payment_id', $transactionIds)
                ->with('supplier:id,name')
                ->get()
                ->keyBy('ifrs_payment_id'));
            $reimbursements = $this->tierOrEmpty(fn () => ReimbursementPayment::whereIn('ifrs_transaction_id', $transactionIds)
                ->with('employee:id,name')
                ->get()
                ->keyBy('ifrs_transaction_id'));

            $rows = $movements
                ->map(function ($movement) use ($accountNames, $transactions, $reconciledTransactionIds, $payments, $billPayments, $reimbursements, $transferTransactionIds, $matched) {
                    $transaction = $transactions->get($movement->transaction_id);
                    if (! $transaction) {
                        return null;
                    }

                    if ($reconciledTransactionIds->contains($movement->transaction_id)) {
                        return null;
                    }

                    // Transfers reconcile per leg: the bank leg a
                    // matched line claimed is gone, the other side's
                    // leg stays listed for its own line.
                    if ($transferTransactionIds->contains($movement->transaction_id)
                        && $matched->get('ledger', collect())->contains((int) $movement->ledger_id)) {
                        return null;
                    }

                    if ($payment = $payments->get($movement->transaction_id)) {
                        [$origin, $reference, $counterparty, $sourceType, $sourceId] = [
                            'Client payment', $payment->payment_number, $payment->client?->name,
                            'payment', $payment->id,
                        ];
                    } elseif ($billPayment = $billPayments->get($movement->transaction_id)) {
                        [$origin, $reference, $counterparty, $sourceType, $sourceId] = [
                            'Supplier payment', $billPayment->payment_number, $billPayment->supplier?->name,
                            'bill_payment', $billPayment->id,
                        ];
                    } elseif ($reimbursement = $reimbursements->get($movement->transaction_id)) {
                        [$origin, $reference, $counterparty, $sourceType, $sourceId] = [
                            'Employee reimbursement', $reimbursement->payment_number, $reimbursement->employee?->name,
                            'reimbursement_payment', $reimbursement->id,
                        ];
                    } else {
                        // Every reversal this app writes narrates as
                        // "Reversal of ..." — surfaced so money-back
                        // entries waiting for their own bank line stand
                        // out. Their reference column carries the payment
                        // number they reverse, which identifies them far
                        // better than the journal number.
                        $origin = Str::startsWith(mb_strtolower((string) $transaction->narration), 'reversal of')
                            ? 'Reversal'
                            : (self::IFRS_TRANSACTION_LABELS[$transaction->transaction_type] ?? 'Ledger entry');
                        [$reference, $counterparty, $sourceType, $sourceId] = [
                            $transaction->reference !== null && $transaction->reference !== '' ? $transaction->reference : $transaction->transaction_no,
                            null,
                            null,
                            null,
                        ];
                    }

                    return [
                        'date' => Carbon::parse($transaction->transaction_date),
                        'account' => $accountNames[$movement->post_account] ?? 'Bank account',
                        'amount' => (float) $movement->amount,
                        'origin' => $origin,
                        'reference' => $reference,
                        'counterparty' => $counterparty,
                        'description' => $transaction->narration,
                        'ledger_id' => (int) $movement->ledger_id,
                        'transaction_id' => (int) $movement->transaction_id,
                        // The ERP record behind the movement, for linking
                        // to it; null for direct postings and reversals.
                        'source_type' => $sourceType,
                        'source_id' => $sourceId,
                        // Postings and their reversals share the reference
                        // (reversals append -REV — BAS settlements,
                        // payroll runs strip it here so the pair nets);
                        // used only to net pairs, stripped before
                        // returning.
                        '_net_key' => $transaction->reference !== null && $transaction->reference !== ''
                            ? preg_replace('/-REV$/', '', $transaction->reference)
                            : 'txn-'.$movement->transaction_id,
                    ];
                })
                ->filter();

            // A posting and its reversal share the transaction reference
            // (a reversal's -REV suffix aside), so group by (bank
            // account, reference) and drop what nets to nothing: no bank
            // impact, nothing to reconcile.
            $nettedOut = $rows
                ->groupBy(fn ($row) => $row['account'].'|'.$row['_net_key'])
                ->filter(fn ($group) => abs($group->sum('amount')) < 0.005)
                ->keys();

            return $rows
                ->reject(fn ($row) => $nettedOut->contains($row['account'].'|'.$row['_net_key']))
                ->map(fn ($row) => collect($row)->except('_net_key')->all())
                ->sortByDesc(fn ($row) => [$row['date']->timestamp, $row['reference']])
                ->values();
        } catch (\Throwable $e) {
            Log::warning('Unreconciled bank-account movements unavailable', [
                'error' => $e->getMessage(),
            ]);

            return collect();
        }
    }

    /**
     * The cash-basis control the screen leads with: what the books say
     * the bank holds — every IFRS BANK account's balance, the
     * expected cash — against what the imported feed implies the bank
     * actually holds. When a stored statement balance anchors the
     * currency (the MT940/camt.053 imports carry opening/closing
     * balances; Wise's CSV does not), the actual side is that closing
     * balance plus every imported line dated after it — exact however
     * shallow the line history. Otherwise the running sum of every
     * imported line stands in (all statuses: pending and ignored lines
     * moved the bank too), per currency — only as good as the import's
     * history, and each bank row says which basis it is on. The gap
     * comes with its two usual components, the bank lines nothing has
     * matched yet and the book movements no bank line accounts for
     * (getUnreconciledBankMovements, FY-bounded), plus whatever
     * residual is left — matching tolerances, grossed-up amounts and,
     * on the anchored basis, whatever feed history the running sum
     * never contained. Lines in currencies other than the entity's
     * are listed but never netted against the books, and without bank
     * accounts on the books there is nothing to compare: the feed
     * lists alone and the gap stays null.
     *
     * @return array{
     *     currency: ?string,
     *     books: list<array{code: string, name: string, balance: float}>,
     *     books_total: float,
     *     bank: list<array{currency: string, balance: float, lines: int, latest: ?Carbon, basis: string, anchor: ?array{date: Carbon, format: string, later_lines: int}}>,
     *     actual: ?float,
     *     gap: ?float,
     *     bank_unmatched_net: float,
     *     books_unmatched_net: float,
     *     residual: ?float,
     * }
     */
    public function bankVsBooks(): array
    {
        $entity = IfrsPosting::resolveEntity();
        $currencyCode = $entity?->currency?->currency_code;

        // The books side: each bank account's exact as-at balance
        // (opening snapshot in force plus ledger movement, the same
        // basis as the trial balance).
        $books = [];
        $booksTotal = 0.0;
        if ($entity !== null) {
            foreach (Account::where('account_type', Account::BANK)->orderBy('code')->get() as $account) {
                $balance = round(OpeningBalances::balanceAt($account, $entity, now()), 2);
                $books[] = ['code' => $account->code, 'name' => $account->name, 'balance' => $balance];
                $booksTotal = round($booksTotal + $balance, 2);
            }
        }

        // The bank side, per currency: the balance the feed implies,
        // with line count and latest date as the staleness cue. A
        // stored statement balance (the MT940/camt.053 imports carry
        // them) anchors it — closing balance plus every imported line
        // dated after it, exact regardless of how far back the line
        // history reaches. Without one the running sum of every line
        // stands in, only as good as the import's history; the basis
        // says which, so a feed-history gap is visible rather than
        // baked into the figure. A currency known only from a
        // statement anchor still lists (every line deduped away, or
        // none imported yet): its closing balance is the actual side.
        // The count aliases as line_count — "lines" is a reserved
        // word on MariaDB.
        $anchors = BankStatement::query()
            ->whereNotNull('closing_balance')
            ->whereNotNull('closing_date')
            ->orderByDesc('closing_date')
            ->get()
            ->groupBy('currency');

        $lineRows = BankTransaction::query()
            ->groupBy('currency')
            ->orderBy('currency')
            ->selectRaw('currency, COUNT(*) as line_count, SUM(amount) as balance, MAX(transaction_date) as latest')
            ->get();

        $bank = $lineRows->pluck('currency')
            ->merge($anchors->keys())
            ->unique()
            ->sort()
            ->values()
            ->map(function (string $currency) use ($lineRows, $anchors) {
                $row = $lineRows->firstWhere('currency', $currency);
                $bank = [
                    'currency' => $currency,
                    'balance' => $row !== null ? round((float) $row->balance, 2) : 0.0,
                    'lines' => $row !== null ? (int) $row->line_count : 0,
                    'latest' => $row !== null && $row->latest !== null ? Carbon::parse($row->latest) : null,
                    'basis' => 'running',
                    'anchor' => null,
                ];

                $anchor = $anchors->get($currency)?->first();
                if ($anchor === null) {
                    return $bank;
                }

                // Lines dated after the anchor's closing date are the
                // movements the statement cannot know about; earlier
                // lines are already inside its closing balance.
                $later = BankTransaction::query()
                    ->where('currency', $currency)
                    ->whereDate('transaction_date', '>', $anchor->closing_date->toDateString())
                    ->get(['amount']);

                $bank['balance'] = round((float) $anchor->closing_balance + $later->sum('amount'), 2);
                $bank['basis'] = 'statement';
                $bank['anchor'] = [
                    'date' => $anchor->closing_date,
                    'format' => $anchor->format,
                    'later_lines' => $later->count(),
                ];

                return $bank;
            })
            ->all();

        // Nothing to compare when the ledger has no bank accounts:
        // the feed's sum is a balance against nothing, and a gap
        // against zero would be meaningless.
        $comparable = $currencyCode !== null && $books !== []
            ? collect($bank)->firstWhere('currency', $currencyCode)
            : null;

        $actual = $comparable !== null ? $comparable['balance'] : null;
        $gap = $actual !== null ? round($actual - $booksTotal, 2) : null;

        // The components: bank movements the matching has not tied to
        // the books yet (pending and ignored alike — both really
        // moved the bank), and book movements still waiting for their
        // bank line. gap ≈ the first minus the second; the residual is
        // what is left over.
        $bankUnmatchedNet = $currencyCode !== null
            ? round((float) BankTransaction::query()
                ->whereIn('status', [BankTransaction::STATUS_PENDING, BankTransaction::STATUS_IGNORED])
                ->where('currency', $currencyCode)
                ->sum('amount'), 2)
            : 0.0;
        $booksUnmatchedNet = round((float) $this->getUnreconciledBankMovements()->sum('amount'), 2);

        return [
            'currency' => $currencyCode,
            'books' => $books,
            'books_total' => $booksTotal,
            'bank' => $bank,
            'actual' => $actual,
            'gap' => $gap,
            'bank_unmatched_net' => $bankUnmatchedNet,
            'books_unmatched_net' => $booksUnmatchedNet,
            'residual' => $gap !== null ? round($gap - ($bankUnmatchedNet - $booksUnmatchedNet), 2) : null,
        ];
    }

    /**
     * Run one payment-tier lookup, degrading to an empty result when
     * the tier is unavailable (e.g. its migration is still pending on
     * this install) instead of failing the whole unreconciled-movements
     * view.
     */
    protected function tierOrEmpty(callable $lookup): Collection
    {
        try {
            return $lookup();
        } catch (\Throwable $e) {
            Log::warning('Reconciliation payment tier unavailable', [
                'error' => $e->getMessage(),
            ]);

            return collect();
        }
    }

    /**
     * Log a reconciliation action to history
     */
    protected function logHistory(
        BankTransaction $bankTransaction,
        string $action,
        string $status,
        ?int $linkedTransactionId = null,
        ?string $linkedTransactionType = null,
        ?string $details = null,
        ?string $notes = null,
        ?array $metadata = null
    ): ReconciliationHistory {
        return ReconciliationHistory::create([
            'bank_transaction_id' => $bankTransaction->id,
            'action' => $action,
            'status' => $status,
            'linked_transaction_id' => $linkedTransactionId,
            'linked_transaction_type' => $linkedTransactionType,
            'details' => $details,
            'notes' => $notes,
            'user_id' => auth()->id(),
            'metadata' => $metadata,
        ]);
    }

    /**
     * Get reconciliation history for a transaction
     */
    public function getHistory(BankTransaction $bankTransaction): Collection
    {
        return ReconciliationHistory::forTransaction($bankTransaction->id)
            ->orderBy('created_at', 'desc')
            ->get();
    }

    /**
     * Get reconciliation history with statistics
     */
    public function getHistoryStats(?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        $query = ReconciliationHistory::query();

        if ($startDate) {
            $query->where('created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->where('created_at', '<=', $endDate);
        }

        $total = $query->count();
        $successful = (clone $query)->where('status', ReconciliationHistory::STATUS_SUCCESS)->count();
        $failed = (clone $query)->where('status', ReconciliationHistory::STATUS_FAILED)->count();

        $byAction = (clone $query)
            ->selectRaw('action, COUNT(*) as count')
            ->groupBy('action')
            ->pluck('count', 'action')
            ->toArray();

        $byUser = (clone $query)
            ->whereNotNull('user_id')
            ->selectRaw('user_id, COUNT(*) as count')
            ->groupBy('user_id')
            ->with('user:id,name,email')
            ->get()
            ->mapWithKeys(fn ($item) => [$item->user?->name ?? 'Unknown' => $item->count])
            ->toArray();

        return [
            'total' => $total,
            'successful' => $successful,
            'failed' => $failed,
            'by_action' => $byAction,
            'by_user' => $byUser,
        ];
    }

    /**
     * Attempt to auto-match a Wise transaction against the books, then
     * — when the strict pass misses — via a learned counterparty rule
     * (a previous match from the same payer/payee resolved to a client
     * or supplier; a fresh unconsumed payment of theirs with a matching
     * amount counts). The strict pass only considers book entries with
     * a bank impact — unreconciled bank-account movements — so it never
     * claims an entry the bank never touched.
     */
    public function matchTransaction(BankTransaction $wiseTransaction): ?int
    {
        $matchedMovement = $this->findMatchingBankMovement($wiseTransaction);

        if ($matchedMovement) {
            $wiseTransaction->markAsMatched($matchedMovement['ledger_id'], 'ledger');

            $this->logHistory(
                $wiseTransaction,
                ReconciliationHistory::ACTION_AUTO_MATCH,
                ReconciliationHistory::STATUS_SUCCESS,
                $matchedMovement['ledger_id'],
                'ledger',
                "Auto-matched to bank movement #{$matchedMovement['ledger_id']} ({$matchedMovement['reference']})"
            );

            $this->learnFromMatch($wiseTransaction);

            return $matchedMovement['ledger_id'];
        }

        $learned = $this->learnedMatchFor($wiseTransaction);
        if ($learned !== null) {
            $wiseTransaction->markAsMatched($learned['id'], $learned['type']);

            $this->logHistory(
                $wiseTransaction,
                ReconciliationHistory::ACTION_AUTO_MATCH,
                ReconciliationHistory::STATUS_SUCCESS,
                $learned['id'],
                $learned['type'],
                "Auto-matched to {$learned['type']} #{$learned['id']} via learned counterparty {$this->counterpartyKey($wiseTransaction)}"
            );

            return $learned['id'];
        }

        $this->logHistory(
            $wiseTransaction,
            ReconciliationHistory::ACTION_AUTO_MATCH,
            ReconciliationHistory::STATUS_FAILED,
            null,
            null,
            'No matching ledger entry found'
        );

        return null;
    }

    /**
     * The normalised counterparty behind a bank line: the payer for
     * money in, the payee (or merchant) for money out. Null when the
     * bank line names nobody — nothing to learn or look up.
     */
    public function counterpartyKey(BankTransaction $transaction): ?string
    {
        $name = $transaction->type === BankTransaction::TYPE_CREDIT
            ? ($transaction->payer_name ?: $transaction->merchant_name)
            : ($transaction->payee_name ?: $transaction->merchant_name);

        if (! $name) {
            return null;
        }

        $key = preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $name)));

        return $key === '' ? null : Str::limit($key, 150, '');
    }

    /**
     * Record what a match taught: which client or supplier the bank
     * counterparty resolved to. Best effort — a learning failure must
     * never fail the match around it.
     */
    protected function learnFromMatch(BankTransaction $transaction): void
    {
        try {
            [$clientId, $supplierId, $employeeId] = match ($transaction->matched_transaction_type) {
                'payment', 'invoice' => [
                    $transaction->matched_transaction_type === 'payment'
                        ? Payment::find($transaction->matched_transaction_id)?->client_id
                        : Invoice::find($transaction->matched_transaction_id)?->client_id,
                    null,
                    null,
                ],
                'bill' => [null, Bill::find($transaction->matched_transaction_id)?->supplier_id, null],
                'bill_payment' => [null, BillPayment::find($transaction->matched_transaction_id)?->supplier_id, null],
                'reimbursement_payment' => [
                    null,
                    null,
                    ReimbursementPayment::find($transaction->matched_transaction_id)?->employee_id,
                ],
                default => [null, null, null], // ledger matches carry no counterparty identity
            };

            if (! $clientId && ! $supplierId && ! $employeeId) {
                return;
            }

            $key = $this->counterpartyKey($transaction);
            if (! $key) {
                return;
            }

            $rule = ReconciliationCounterpartyRule::firstOrNew(
                ['match_key' => $key, 'direction' => $transaction->type]
            );
            $rule->fill([
                'client_id' => $clientId,
                'supplier_id' => $supplierId,
                'employee_id' => $employeeId,
                'last_matched_at' => now(),
            ]);
            $rule->times_matched = ($rule->times_matched ?? 0) + 1;
            $rule->save();
        } catch (\Exception $e) {
            Log::warning('Failed to learn reconciliation counterparty rule', [
                'bank_transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The rule learned for a bank line's counterparty, when its
     * direction matches the rule's.
     */
    protected function counterpartyRuleFor(BankTransaction $transaction, string $direction): ?ReconciliationCounterpartyRule
    {
        $key = $this->counterpartyKey($transaction);
        if (! $key || $transaction->type !== $direction) {
            return null;
        }

        return ReconciliationCounterpartyRule::where('match_key', $key)
            ->where('direction', $direction)
            ->first();
    }

    /**
     * The learned pass for one bank line: if its counterparty previously
     * resolved to a client (credits) or supplier (debits), look for a
     * fresh payment of theirs — matching amount and date window, not
     * already consumed by another matched bank line.
     *
     * @return array{type: string, id: int}|null
     */
    protected function learnedMatchFor(BankTransaction $transaction): ?array
    {
        $key = $this->counterpartyKey($transaction);
        if (! $key) {
            return null;
        }

        $rule = $this->counterpartyRuleFor($transaction, $transaction->type);
        if (! $rule) {
            return null;
        }

        // Bank debits are stored negative while bill totals (and
        // payment amounts) are positive — compare magnitudes.
        $amount = abs((float) $transaction->amount);
        $dateFrom = $transaction->transaction_date->copy()->subDays(self::DATE_TOLERANCE_DAYS);
        $dateTo = $transaction->transaction_date->copy()->addDays(self::DATE_TOLERANCE_DAYS);

        if ($rule->client_id && $transaction->type === BankTransaction::TYPE_CREDIT) {
            $payment = Payment::query()
                ->where('client_id', $rule->client_id)
                ->where('status', Payment::STATUS_COMPLETED)
                ->whereBetween('amount', [$amount - self::AMOUNT_TOLERANCE, $amount + self::AMOUNT_TOLERANCE])
                ->whereBetween('payment_date', [$dateFrom, $dateTo])
                ->whereNotExists(function ($query) use ($transaction) {
                    $query->selectRaw('1')
                        ->from('bank_transactions')
                        ->whereColumn('matched_transaction_id', 'payments.id')
                        ->where('matched_transaction_type', 'payment')
                        ->where('status', BankTransaction::STATUS_MATCHED)
                        ->when($transaction->exists, fn ($q) => $q->where('id', '!=', $transaction->id));
                })
                ->orderBy('payment_date')
                ->first();

            if ($payment) {
                return ['type' => 'payment', 'id' => $payment->id];
            }
        }

        if ($rule->supplier_id && $transaction->type === BankTransaction::TYPE_DEBIT) {
            $billPayment = BillPayment::query()
                ->where('supplier_id', $rule->supplier_id)
                ->where('status', BillPayment::STATUS_COMPLETED)
                ->whereBetween('amount', [$amount - self::AMOUNT_TOLERANCE, $amount + self::AMOUNT_TOLERANCE])
                ->whereBetween('payment_date', [$dateFrom, $dateTo])
                ->whereNotExists(function ($query) use ($transaction) {
                    $query->selectRaw('1')
                        ->from('bank_transactions')
                        ->whereColumn('matched_transaction_id', 'bill_payments.id')
                        ->where('matched_transaction_type', 'bill_payment')
                        ->where('status', BankTransaction::STATUS_MATCHED)
                        ->when($transaction->exists, fn ($q) => $q->where('id', '!=', $transaction->id));
                })
                ->orderBy('payment_date')
                ->first();

            if ($billPayment) {
                return ['type' => 'bill_payment', 'id' => $billPayment->id];
            }
        }

        // Employee reimbursements are bank debits too: the transfer paying
        // an employee back for expenses they financed.
        if ($rule->employee_id && $transaction->type === BankTransaction::TYPE_DEBIT) {
            $reimbursement = ReimbursementPayment::query()
                ->where('employee_id', $rule->employee_id)
                ->where('status', ReimbursementPayment::STATUS_COMPLETED)
                ->whereBetween('amount', [$amount - self::AMOUNT_TOLERANCE, $amount + self::AMOUNT_TOLERANCE])
                ->whereBetween('payment_date', [$dateFrom, $dateTo])
                ->whereNotExists(function ($query) use ($transaction) {
                    $query->selectRaw('1')
                        ->from('bank_transactions')
                        ->whereColumn('matched_transaction_id', 'reimbursement_payments.id')
                        ->where('matched_transaction_type', 'reimbursement_payment')
                        ->where('status', BankTransaction::STATUS_MATCHED)
                        ->when($transaction->exists, fn ($q) => $q->where('id', '!=', $transaction->id));
                })
                ->orderBy('payment_date')
                ->first();

            if ($reimbursement) {
                return ['type' => 'reimbursement_payment', 'id' => $reimbursement->id];
            }
        }

        return null;
    }

    /**
     * Find an unreconciled bank movement for a bank line: same
     * direction (money-in movements pair with credit lines), amount
     * within tolerance, date within tolerance, and a matching
     * reference. The old ledger-wide query matched entries on any
     * account; bank reconciliation only clears entries that touched
     * the bank, and movements already reconciled by another line are
     * excluded at the source.
     *
     * @return array|null the movement row, or null when none matches
     */
    private function findMatchingBankMovement(BankTransaction $wiseTransaction): ?array
    {
        if (empty($wiseTransaction->reference)) {
            // Without a reference an amount+date coincidence is not
            // evidence — leave the line to the learned or manual pass.
            return null;
        }

        $amount = abs((float) $wiseTransaction->amount);

        return $this->getUnreconciledBankMovements()
            ->first(function ($movement) use ($wiseTransaction, $amount) {
                $sameDirection = $wiseTransaction->type === BankTransaction::TYPE_CREDIT
                    ? $movement['amount'] > 0
                    : $movement['amount'] < 0;

                return $sameDirection
                    && abs(abs($movement['amount']) - $amount) <= self::AMOUNT_TOLERANCE
                    && abs($wiseTransaction->transaction_date->diffInDays($movement['date'])) <= self::DATE_TOLERANCE_DAYS
                    && $this->referencesMatch($wiseTransaction->reference, (string) $movement['reference']);
            });
    }

    /**
     * Auto-match all pending transactions
     */
    public function autoMatchAll(): array
    {
        $matched = 0;
        $unmatched = 0;
        $errors = [];

        $pendingTransactions = BankTransaction::pending()->get();

        foreach ($pendingTransactions as $transaction) {
            try {
                if ($this->matchTransaction($transaction)) {
                    $matched++;
                } else {
                    $unmatched++;
                }
            } catch (\Exception $e) {
                $errors[] = "Transaction {$transaction->id}: ".$e->getMessage();
                $unmatched++;
            }
        }

        return [
            'matched' => $matched,
            'unmatched' => $unmatched,
            'errors' => $errors,
        ];
    }

    /**
     * Manual match a Wise transaction to a ledger entry
     */
    public function manualMatch(BankTransaction $wiseTransaction, int $ledgerId, string $type = 'ledger'): bool
    {
        $wiseTransaction->markAsMatched($ledgerId, $type);

        return true;
    }

    /**
     * Check if references match
     */
    private function referencesMatch(string $wiseRef, ?string $ledgerRef): bool
    {
        if (empty($ledgerRef)) {
            return false;
        }

        // Normalize references for comparison
        $wiseRef = strtoupper(trim($wiseRef));
        $ledgerRef = strtoupper(trim($ledgerRef));

        // Exact match
        if ($wiseRef === $ledgerRef) {
            return true;
        }

        // Check if one contains the other
        if (str_contains($wiseRef, $ledgerRef) || str_contains($ledgerRef, $wiseRef)) {
            return true;
        }

        // Extract numbers and compare
        preg_match_all('/\d+/', $wiseRef, $wiseNums);
        preg_match_all('/\d+/', $ledgerRef, $ledgerNums);

        if (! empty($wiseNums[0]) && ! empty($ledgerNums[0])) {
            $wiseNum = end($wiseNums[0]);
            $ledgerNum = end($ledgerNums[0]);
            if ($wiseNum === $ledgerNum) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get tolerance settings
     */
    public function getTolerances(): array
    {
        return [
            'amount_tolerance' => self::AMOUNT_TOLERANCE,
            'date_tolerance_days' => self::DATE_TOLERANCE_DAYS,
        ];
    }

    /**
     * Ignore a bank transaction (mark as non-business)
     *
     * @param  BankTransaction  $bankTransaction  The transaction to ignore
     * @param  string|null  $reason  Reason for ignoring
     * @return bool Success status
     */
    public function ignoreTransaction(BankTransaction $bankTransaction, ?string $reason = null): bool
    {
        // Cannot ignore already matched transactions
        if ($bankTransaction->status === BankTransaction::STATUS_MATCHED) {
            Log::warning('Cannot ignore matched bank transaction', [
                'bank_transaction_id' => $bankTransaction->id,
            ]);

            return false;
        }

        // Cannot ignore already ignored transactions
        if ($bankTransaction->status === BankTransaction::STATUS_IGNORED) {
            Log::warning('Bank transaction is already ignored', [
                'bank_transaction_id' => $bankTransaction->id,
            ]);

            return false;
        }

        try {
            $ignoreReason = $reason ?? 'Marked as non-business transaction';
            $ignoreReason .= ' on '.now()->toDateTimeString();

            $bankTransaction->markAsIgnored($ignoreReason);

            Log::info('Bank transaction ignored', [
                'bank_transaction_id' => $bankTransaction->id,
                'reason' => $ignoreReason,
                'ignored_by' => auth()->id() ?? 'system',
            ]);

            // Log to history
            $this->logHistory(
                $bankTransaction,
                ReconciliationHistory::ACTION_IGNORE,
                ReconciliationHistory::STATUS_SUCCESS,
                null,
                null,
                $ignoreReason
            );

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to ignore bank transaction', [
                'bank_transaction_id' => $bankTransaction->id,
                'error' => $e->getMessage(),
            ]);

            $this->logHistory(
                $bankTransaction,
                ReconciliationHistory::ACTION_IGNORE,
                ReconciliationHistory::STATUS_FAILED,
                null,
                null,
                $e->getMessage()
            );

            return false;
        }
    }

    /**
     * Ignore multiple bank transactions in batch
     *
     * @param  array  $transactionIds  Array of transaction IDs to ignore
     * @param  string|null  $reason  Reason for ignoring
     * @return array Results with counts
     */
    public function ignoreTransactions(array $transactionIds, ?string $reason = null): array
    {
        $ignored = 0;
        $skipped = 0;
        $errors = [];

        foreach ($transactionIds as $id) {
            $bankTxn = BankTransaction::find($id);

            if (! $bankTxn) {
                $errors[] = ['id' => $id, 'error' => 'Transaction not found'];

                continue;
            }

            if ($this->ignoreTransaction($bankTxn, $reason)) {
                $ignored++;
            } else {
                $skipped++;
            }
        }

        return [
            'ignored' => $ignored,
            'skipped' => $skipped,
            'errors' => $errors,
        ];
    }

    /**
     * Restore an ignored transaction back to pending
     *
     * @param  BankTransaction  $bankTransaction  The ignored transaction to restore
     * @return bool Success status
     */
    public function restoreIgnoredTransaction(BankTransaction $bankTransaction): bool
    {
        if ($bankTransaction->status !== BankTransaction::STATUS_IGNORED) {
            Log::warning('Bank transaction is not ignored', [
                'bank_transaction_id' => $bankTransaction->id,
                'current_status' => $bankTransaction->status,
            ]);

            return false;
        }

        try {
            $bankTransaction->update([
                'status' => BankTransaction::STATUS_PENDING,
                'notes' => $bankTransaction->notes
                    ? $bankTransaction->notes."\n".'Restored from ignored on '.now()->toDateTimeString()
                    : 'Restored from ignored on '.now()->toDateTimeString(),
            ]);

            Log::info('Ignored bank transaction restored to pending', [
                'bank_transaction_id' => $bankTransaction->id,
                'restored_by' => auth()->id() ?? 'system',
            ]);

            // Log to history
            $this->logHistory(
                $bankTransaction,
                ReconciliationHistory::ACTION_UNIGNORE,
                ReconciliationHistory::STATUS_SUCCESS,
                null,
                null,
                'Restored from ignored status to pending'
            );

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to restore ignored bank transaction', [
                'bank_transaction_id' => $bankTransaction->id,
                'error' => $e->getMessage(),
            ]);

            $this->logHistory(
                $bankTransaction,
                ReconciliationHistory::ACTION_UNIGNORE,
                ReconciliationHistory::STATUS_FAILED,
                null,
                null,
                $e->getMessage()
            );

            return false;
        }
    }

    /**
     * Manually link a bank transaction to an existing IFRS transaction
     *
     * @param  BankTransaction  $bankTransaction  The bank transaction to link
     * @param  string  $transactionType  The type of IFRS transaction (invoice, payment, bill, ledger)
     * @param  int  $transactionId  The ID of the IFRS transaction
     * @param  string|null  $notes  Optional notes explaining the manual link
     * @return bool Success status
     */
    public function manualOverrideLink(
        BankTransaction $bankTransaction,
        string $transactionType,
        int $transactionId,
        ?string $notes = null
    ): bool {
        $this->lastLinkError = null;
        $this->lastLinkClaimBankLineId = null;

        // Validate transaction type ('expense' kept as a legacy alias)
        $validTypes = ['invoice', 'payment', 'bill', 'bill_payment', 'reimbursement_payment', 'expense', 'ledger'];
        if (! in_array($transactionType, $validTypes)) {
            $this->lastLinkError = 'invalid_type';
            Log::warning('Invalid transaction type for manual override', [
                'transaction_type' => $transactionType,
                'bank_transaction_id' => $bankTransaction->id,
            ]);

            return false;
        }

        // Validate that the transaction exists based on type
        $transaction = $this->findTransaction($transactionType, $transactionId);
        if (! $transaction) {
            $this->lastLinkError = 'not_found';
            Log::error('Transaction not found for manual override', [
                'transaction_type' => $transactionType,
                'transaction_id' => $transactionId,
            ]);

            return false;
        }

        // Validate transaction is not already matched
        if ($bankTransaction->status === BankTransaction::STATUS_MATCHED) {
            $this->lastLinkError = 'bank_line_matched';
            Log::warning('Bank transaction already matched, cannot manually override', [
                'bank_transaction_id' => $bankTransaction->id,
            ]);

            return false;
        }

        // A payment target is a money movement — once one bank line has
        // reconciled it, another cannot claim it again (the learned
        // matcher enforces the same no-reuse rule).
        if (in_array($transactionType, ['payment', 'bill_payment', 'reimbursement_payment'], true)
            && ($claim = BankTransaction::query()
                ->where('status', BankTransaction::STATUS_MATCHED)
                ->where('matched_transaction_type', $transactionType)
                ->where('matched_transaction_id', $transactionId)
                ->first()) !== null
        ) {
            $this->lastLinkError = 'target_reconciled';
            $this->lastLinkClaimBankLineId = (int) $claim->id;
            Log::warning('Target transaction already reconciled by another bank line', [
                'transaction_type' => $transactionType,
                'transaction_id' => $transactionId,
                'bank_transaction_id' => $bankTransaction->id,
                'claimed_by' => $claim->id,
            ]);

            return false;
        }

        try {
            // Build notes with explanation
            $linkNotes = $notes ?? "Manually linked to {$transactionType} #{$transactionId}";
            $linkNotes .= ' on '.now()->toDateTimeString();

            // Mark the bank transaction as matched with manual override
            $bankTransaction->update([
                'status' => BankTransaction::STATUS_MATCHED,
                'matched_transaction_id' => $transactionId,
                'matched_transaction_type' => $transactionType,
                'matched_at' => now(),
                'notes' => $bankTransaction->notes
                    ? $bankTransaction->notes."\n".$linkNotes
                    : $linkNotes,
            ]);

            Log::info('Bank transaction manually linked to IFRS transaction', [
                'bank_transaction_id' => $bankTransaction->id,
                'transaction_type' => $transactionType,
                'transaction_id' => $transactionId,
                'linked_by' => auth()->id() ?? 'system',
            ]);

            // Log to history
            $this->logHistory(
                $bankTransaction,
                ReconciliationHistory::ACTION_MANUAL_MATCH,
                ReconciliationHistory::STATUS_SUCCESS,
                $transactionId,
                $transactionType,
                $linkNotes
            );

            // Teach the counterparty rule so future lines can auto-match.
            $this->learnFromMatch($bankTransaction->refresh());

            return true;

        } catch (\Exception $e) {
            $this->lastLinkError = 'exception';
            Log::error('Failed to manually link bank transaction', [
                'bank_transaction_id' => $bankTransaction->id,
                'transaction_type' => $transactionType,
                'transaction_id' => $transactionId,
                'error' => $e->getMessage(),
            ]);

            $this->logHistory(
                $bankTransaction,
                ReconciliationHistory::ACTION_MANUAL_MATCH,
                ReconciliationHistory::STATUS_FAILED,
                $transactionId,
                $transactionType,
                $e->getMessage()
            );

            return false;
        }
    }

    /**
     * Find an IFRS transaction by type and ID
     *
     * @param  string  $type  Transaction type (invoice, payment, bill, ledger)
     * @param  int  $id  Transaction ID
     * @return mixed|null The transaction or null
     */
    protected function findTransaction(string $type, int $id): mixed
    {
        return match ($type) {
            'invoice' => Invoice::find($id),
            'payment' => Payment::find($id),
            'bill', 'expense' => Bill::find($id),
            'bill_payment' => BillPayment::find($id),
            'reimbursement_payment' => ReimbursementPayment::find($id),
            'ledger' => Ledger::find($id),
            default => null,
        };
    }

    /**
     * Subquery matching payment targets another matched bank line has
     * already reconciled — the learned matcher's no-reuse rule. The
     * candidate tiers pair it with whereNotExists (hide the claimed);
     * the already-reconciled counter-list pairs it with whereExists
     * (surface exactly those, named).
     */
    protected function alreadyReconciled(string $type): \Closure
    {
        $table = match ($type) {
            'bill_payment' => 'bill_payments.id',
            'reimbursement_payment' => 'reimbursement_payments.id',
            default => 'payments.id',
        };

        return function ($query) use ($type, $table) {
            $query->selectRaw('1')
                ->from('bank_transactions')
                ->whereColumn('matched_transaction_id', $table)
                ->where('matched_transaction_type', $type)
                ->where('status', BankTransaction::STATUS_MATCHED);
        };
    }

    /**
     * Get available transactions for manual linking
     *
     * A bank line is a money movement, so by default it is offered
     * payments — client payments for money in, supplier payments (bill
     * payments) and employee reimbursements for money out — never the
     * invoice/bill documents or their ledger entries. When no payment
     * was made or received, the fallback tier offers unreconciled bank
     * movements (reversals and other direct postings) to match
     * against. An explicit $type still selects any single tier for
     * programmatic callers.
     *
     * @param  BankTransaction  $bankTransaction  The bank transaction to match
     * @param  string  $type  Filter by transaction type (optional)
     * @param  int  $limit  Limit results
     * @param  array{days?: int, q?: ?string}  $opts  days widens the date window
     *                                                (the manual screen uses 14 —
     *                                                bank lag exceeds the strict
     *                                                matcher's 3); q filters
     *                                                candidates by reference or
     *                                                counterparty name, case-
     *                                                insensitive, and drops the
     *                                                amount constraint so partial
     *                                                or grossed-up payments stay
     *                                                findable.
     * @return Collection Available transactions
     */
    public function getAvailableTransactionsForLinking(
        BankTransaction $bankTransaction,
        ?string $type = null,
        int $limit = 50,
        array $opts = []
    ): Collection {
        $days = max(1, (int) ($opts['days'] ?? self::DATE_TOLERANCE_DAYS));
        $q = isset($opts['q']) && trim((string) $opts['q']) !== '' ? mb_strtolower(trim((string) $opts['q'])) : null;
        // Bank debits are stored negative while invoice/payment/bill
        // amounts are positive — compare magnitudes.
        $amount = abs((float) $bankTransaction->amount);
        $dateFrom = $bankTransaction->transaction_date->copy()->subDays($days);
        $dateTo = $bankTransaction->transaction_date->copy()->addDays($days);
        // Searching drops the amount constraint so fee-adjusted or
        // split movements stay findable by reference or name.
        $tolerance = $q !== null ? null : self::AMOUNT_TOLERANCE;

        // Default to the payment tier(s) matching the money's direction —
        // money out can be either a supplier payment or an employee
        // reimbursement, so debits search both.
        $types = $type !== null
            ? [$type]
            : ($bankTransaction->type === BankTransaction::TYPE_CREDIT
                ? ['payment']
                : ['bill_payment', 'reimbursement_payment']);

        $results = collect();

        // Search invoices if an invoice tier was requested
        if (in_array('invoice', $types)) {
            $invoices = Invoice::query()
                ->when($tolerance !== null, fn ($query) => $query->whereBetween('total', [
                    $amount - $tolerance,
                    $amount + $tolerance,
                ]))
                ->whereBetween('issue_date', [$dateFrom, $dateTo])
                ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIALLY_PAID])
                ->limit($limit)
                ->get()
                ->map(function ($invoice) {
                    return [
                        'type' => 'invoice',
                        'id' => $invoice->id,
                        'reference' => $invoice->invoice_number,
                        'amount' => $invoice->total,
                        'date' => $invoice->issue_date,
                        'client' => $invoice->client?->name ?? 'Unknown',
                        'status' => $invoice->status,
                    ];
                });
            $results = $results->merge($invoices);
        }

        // Search payments if a payment tier was requested
        if (in_array('payment', $types)) {
            $payments = Payment::query()
                ->when($tolerance !== null, fn ($query) => $query->whereBetween('amount', [
                    $amount - $tolerance,
                    $amount + $tolerance,
                ]))
                // Search predicates belong in the query, before the
                // limit — an in-memory filter would only see the first
                // $limit rows the database happened to return.
                ->when($q !== null, fn ($query) => $query->where(function ($w) use ($q) {
                    $w->where('payment_number', 'like', "%{$q}%")
                        ->orWhere('reference', 'like', "%{$q}%")
                        ->orWhereHas('client', fn ($c) => $c->where('name', 'like', "%{$q}%"));
                }))
                ->whereBetween('payment_date', [$dateFrom, $dateTo])
                ->where('status', Payment::STATUS_COMPLETED)
                ->whereNotExists($this->alreadyReconciled('payment'))
                ->limit($limit)
                ->get()
                ->map(function ($payment) {
                    return [
                        'type' => 'payment',
                        'id' => $payment->id,
                        'reference' => $payment->payment_number,
                        'amount' => $payment->amount,
                        'date' => $payment->payment_date,
                        'client' => $payment->client?->name ?? 'Unknown',
                        'status' => $payment->status,
                    ];
                });
            $results = $results->merge($payments);
        }

        // Search bills if a bill tier was requested
        if (in_array('bill', $types)) {
            $bills = Bill::query()
                ->when($tolerance !== null, fn ($query) => $query->whereBetween('total', [
                    $amount - $tolerance,
                    $amount + $tolerance,
                ]))
                ->whereBetween('bill_date', [$dateFrom, $dateTo])
                ->whereIn('status', [Bill::STATUS_OPEN, Bill::STATUS_PAID, Bill::STATUS_PARTIALLY_PAID])
                ->limit($limit)
                ->get()
                ->map(function ($bill) {
                    return [
                        'type' => 'bill',
                        'id' => $bill->id,
                        'reference' => $bill->reference ?? $bill->bill_number,
                        'amount' => $bill->total,
                        'date' => $bill->bill_date,
                        'supplier' => $bill->supplier?->name ?? 'Unknown',
                        'status' => $bill->status,
                    ];
                });
            $results = $results->merge($bills);
        }

        // Search bill payments (supplier payments) if requested — money
        // paid out to suppliers is recorded here, not in the
        // client-facing payments table.
        if (in_array('bill_payment', $types)) {
            $billPayments = BillPayment::query()
                ->when($tolerance !== null, fn ($query) => $query->whereBetween('amount', [
                    $amount - $tolerance,
                    $amount + $tolerance,
                ]))
                ->when($q !== null, fn ($query) => $query->where(function ($w) use ($q) {
                    $w->where('payment_number', 'like', "%{$q}%")
                        ->orWhere('reference', 'like', "%{$q}%")
                        ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$q}%"));
                }))
                ->whereBetween('payment_date', [$dateFrom, $dateTo])
                ->where('status', BillPayment::STATUS_COMPLETED)
                ->whereNotExists($this->alreadyReconciled('bill_payment'))
                ->limit($limit)
                ->get()
                ->map(function ($billPayment) {
                    return [
                        'type' => 'bill_payment',
                        'id' => $billPayment->id,
                        'reference' => $billPayment->payment_number,
                        'amount' => $billPayment->amount,
                        'date' => $billPayment->payment_date,
                        'supplier' => $billPayment->supplier?->name ?? 'Unknown',
                        'status' => $billPayment->status,
                    ];
                });
            $results = $results->merge($billPayments);
        }

        // Search reimbursement payments if requested — money paid out to
        // employees for expenses they financed is recorded here, not in
        // bill payments (which never touch the bank for those).
        if (in_array('reimbursement_payment', $types)) {
            $reimbursements = ReimbursementPayment::query()
                ->when($tolerance !== null, fn ($query) => $query->whereBetween('amount', [
                    $amount - $tolerance,
                    $amount + $tolerance,
                ]))
                ->when($q !== null, fn ($query) => $query->where(function ($w) use ($q) {
                    $w->where('payment_number', 'like', "%{$q}%")
                        ->orWhere('reference', 'like', "%{$q}%")
                        ->orWhereHas('employee', fn ($e) => $e->where('name', 'like', "%{$q}%"));
                }))
                ->whereBetween('payment_date', [$dateFrom, $dateTo])
                ->where('status', ReimbursementPayment::STATUS_COMPLETED)
                ->whereNotExists($this->alreadyReconciled('reimbursement_payment'))
                ->limit($limit)
                ->get()
                ->map(function ($reimbursement) {
                    return [
                        'type' => 'reimbursement_payment',
                        'id' => $reimbursement->id,
                        'reference' => $reimbursement->payment_number,
                        'amount' => $reimbursement->amount,
                        'date' => $reimbursement->payment_date,
                        'employee' => $reimbursement->employee?->name ?? 'Unknown',
                        'status' => $reimbursement->status,
                    ];
                });
            $results = $results->merge($reimbursements);
        }

        // Fallback tier: book entries with a bank impact but no payment
        // behind them — reversals and other direct postings. When no
        // payment was made or received, the bank line can still clear
        // against the movement itself. Sourced from the
        // unreconciled-movements view, so anything another matched line
        // already reconciled is never offered twice; movements traced to
        // a payment are skipped here because the payment tiers above
        // already offer those.
        if ($type === null || $type === 'ledger') {
            $movementCandidates = $this->getUnreconciledBankMovements()
                ->filter(function ($movement) use ($bankTransaction, $amount, $tolerance, $dateFrom, $dateTo) {
                    if (in_array($movement['origin'], ['Client payment', 'Supplier payment', 'Employee reimbursement'], true)) {
                        return false;
                    }

                    // Direction: money-in movements pair with credit lines.
                    $sameDirection = $bankTransaction->type === BankTransaction::TYPE_CREDIT
                        ? $movement['amount'] > 0
                        : $movement['amount'] < 0;
                    if (! $sameDirection) {
                        return false;
                    }

                    if ($tolerance !== null && abs(abs($movement['amount']) - $amount) > $tolerance) {
                        return false;
                    }

                    return $movement['date']->between($dateFrom, $dateTo);
                })
                ->map(function ($movement) {
                    return [
                        'type' => 'ledger',
                        'id' => $movement['ledger_id'],
                        'reference' => $movement['reference'] !== null && $movement['reference'] !== ''
                            ? $movement['reference']
                            : "Ledger-{$movement['ledger_id']}",
                        'amount' => abs($movement['amount']),
                        'date' => $movement['date'],
                        'account' => $movement['counterparty']
                            ? "{$movement['counterparty']} ({$movement['origin']})"
                            : "{$movement['origin']} — {$movement['account']}",
                        'entry_type' => $movement['amount'] > 0 ? 'D' : 'C',
                    ];
                });
            $results = $results->merge($movementCandidates);
        }

        if ($q !== null) {
            $results = $results->filter(function ($candidate) use ($q) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $candidate['reference'] ?? null,
                    $candidate['client'] ?? null,
                    $candidate['supplier'] ?? null,
                    $candidate['employee'] ?? null,
                    $candidate['account'] ?? null,
                ])));

                return str_contains($haystack, $q);
            });
        }

        return $results->take($limit);
    }

    /**
     * The counter-list to a search: payment-tier records the query
     * names that another matched bank line has already reconciled.
     * The candidate search deliberately hides those (the no-reuse
     * rule), which until Dec 2026 read on screen as "cannot be found"
     * — the payment existed, was completed, was in the window, and was
     * claimed by its own earlier match. Each row carries the claiming
     * bank line so the screener can see where the payment went.
     *
     * Mirrors the search tiers (direction-picked, reference/name
     * predicates, no amount constraint) over the same window the
     * search uses.
     *
     * @param  array{days?: int}  $opts  days widens the date window (the match screen passes the configured search window)
     * @return Collection<int, array{
     *     type: string, id: int, reference: mixed, amount: mixed, date: mixed,
     *     counterparty: ?string, claim_id: int, claim_description: ?string,
     *     claim_amount: float, claim_date: ?Carbon, claim_matched_at: ?Carbon,
     * }>
     */
    public function getAlreadyReconciledMatches(
        BankTransaction $bankTransaction,
        string $q,
        array $opts = []
    ): Collection {
        $q = mb_strtolower(trim($q));
        if ($q === '') {
            return collect();
        }

        $days = max(1, (int) ($opts['days'] ?? config('reconciliation.search_window', 60)));
        $dateFrom = $bankTransaction->transaction_date->copy()->subDays($days);
        $dateTo = $bankTransaction->transaction_date->copy()->addDays($days);

        $rows = collect();

        if ($bankTransaction->type === BankTransaction::TYPE_CREDIT) {
            Payment::query()
                ->where(function ($w) use ($q) {
                    $w->where('payment_number', 'like', "%{$q}%")
                        ->orWhere('reference', 'like', "%{$q}%")
                        ->orWhereHas('client', fn ($c) => $c->where('name', 'like', "%{$q}%"));
                })
                ->whereBetween('payment_date', [$dateFrom, $dateTo])
                ->where('status', Payment::STATUS_COMPLETED)
                ->whereExists($this->alreadyReconciled('payment'))
                ->limit(50)
                ->get()
                ->each(fn ($payment) => $rows->push([
                    'type' => 'payment',
                    'id' => $payment->id,
                    'reference' => $payment->payment_number,
                    'amount' => $payment->amount,
                    'date' => $payment->payment_date,
                    'counterparty' => $payment->client?->name ?? 'Unknown',
                ]));
        } else {
            BillPayment::query()
                ->where(function ($w) use ($q) {
                    $w->where('payment_number', 'like', "%{$q}%")
                        ->orWhere('reference', 'like', "%{$q}%")
                        ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$q}%"));
                })
                ->whereBetween('payment_date', [$dateFrom, $dateTo])
                ->where('status', BillPayment::STATUS_COMPLETED)
                ->whereExists($this->alreadyReconciled('bill_payment'))
                ->limit(50)
                ->get()
                ->each(fn ($billPayment) => $rows->push([
                    'type' => 'bill_payment',
                    'id' => $billPayment->id,
                    'reference' => $billPayment->payment_number,
                    'amount' => $billPayment->amount,
                    'date' => $billPayment->payment_date,
                    'counterparty' => $billPayment->supplier?->name ?? 'Unknown',
                ]));

            ReimbursementPayment::query()
                ->where(function ($w) use ($q) {
                    $w->where('payment_number', 'like', "%{$q}%")
                        ->orWhere('reference', 'like', "%{$q}%")
                        ->orWhereHas('employee', fn ($e) => $e->where('name', 'like', "%{$q}%"));
                })
                ->whereBetween('payment_date', [$dateFrom, $dateTo])
                ->where('status', ReimbursementPayment::STATUS_COMPLETED)
                ->whereExists($this->alreadyReconciled('reimbursement_payment'))
                ->limit(50)
                ->get()
                ->each(fn ($reimbursement) => $rows->push([
                    'type' => 'reimbursement_payment',
                    'id' => $reimbursement->id,
                    'reference' => $reimbursement->payment_number,
                    'amount' => $reimbursement->amount,
                    'date' => $reimbursement->payment_date,
                    'counterparty' => $reimbursement->employee?->name ?? 'Unknown',
                ]));
        }

        if ($rows->isEmpty()) {
            return $rows;
        }

        // The claiming bank line for each target, keyed for lookup.
        $claims = BankTransaction::matched()
            ->whereNotNull('matched_transaction_id')
            ->get(['id', 'matched_transaction_type', 'matched_transaction_id', 'description', 'amount', 'transaction_date', 'matched_at'])
            ->groupBy('matched_transaction_type')
            ->map(fn ($group) => $group->keyBy(fn ($line) => (int) $line->matched_transaction_id));

        return $rows
            ->map(fn ($row) => ($claim = $claims->get($row['type'])?->get($row['id'])) !== null ? $row + [
                'claim_id' => (int) $claim->id,
                'claim_description' => $claim->description,
                'claim_amount' => (float) $claim->amount,
                'claim_date' => $claim->transaction_date,
                'claim_matched_at' => $claim->matched_at,
            ] : null)
            ->filter()
            ->values();
    }

    /**
     * Unlink a previously matched bank transaction
     *
     * @param  BankTransaction  $bankTransaction  The bank transaction to unlink
     * @param  string|null  $reason  Reason for unlinking
     * @return bool Success status
     */
    public function unlinkTransaction(BankTransaction $bankTransaction, ?string $reason = null): bool
    {
        if ($bankTransaction->status !== BankTransaction::STATUS_MATCHED) {
            return false;
        }

        try {
            $previousMatch = [
                'previous_transaction_id' => $bankTransaction->matched_transaction_id,
                'previous_transaction_type' => $bankTransaction->matched_transaction_type,
                'previous_matched_at' => $bankTransaction->matched_at,
            ];

            $bankTransaction->update([
                'status' => BankTransaction::STATUS_PENDING,
                'matched_transaction_id' => null,
                'matched_transaction_type' => null,
                'matched_at' => null,
                'notes' => $bankTransaction->notes
                    ? $bankTransaction->notes."\n".'Unlinked on '.now()->toDateTimeString().'. Reason: '.($reason ?? 'No reason provided')
                    : 'Unlinked on '.now()->toDateTimeString().'. Reason: '.($reason ?? 'No reason provided'),
            ]);

            Log::info('Bank transaction unlinked', [
                'bank_transaction_id' => $bankTransaction->id,
                'previous_match' => $previousMatch,
                'reason' => $reason,
            ]);

            // Log to history
            $this->logHistory(
                $bankTransaction,
                ReconciliationHistory::ACTION_UNMATCH,
                ReconciliationHistory::STATUS_SUCCESS,
                $previousMatch['previous_transaction_id'],
                $previousMatch['previous_transaction_type'],
                'Unlinked previous match. Reason: '.($reason ?? 'No reason provided'),
                null,
                ['previous_match' => $previousMatch]
            );

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to unlink bank transaction', [
                'bank_transaction_id' => $bankTransaction->id,
                'error' => $e->getMessage(),
            ]);

            $this->logHistory(
                $bankTransaction,
                ReconciliationHistory::ACTION_UNMATCH,
                ReconciliationHistory::STATUS_FAILED,
                null,
                null,
                $e->getMessage()
            );

            return false;
        }
    }
}
