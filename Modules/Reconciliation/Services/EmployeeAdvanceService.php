<?php

namespace Modules\Reconciliation\Services;

use App\Services\IfrsPosting;
use App\Services\PeriodLockService;
use Carbon\Carbon;
use IFRS\Models\Account;
use IFRS\Models\Ledger;
use IFRS\Models\LineItem;
use IFRS\Models\Transaction;
use IFRS\Scopes\EntityScope;
use IFRS\Transactions\JournalEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Payroll\Models\Employee;
use Modules\Payroll\Models\EmployeeAdvance;
use Modules\Reconciliation\Models\BankTransaction;
use Modules\Reconciliation\Models\ReconciliationHistory;

/**
 * Records a personal spend that landed on the business account as an
 * employee advance — money the staff member now owes (money-out
 * lines: Dr Employee Advances / Cr bank). The advance is a tracked
 * debt: the pay run screen shows the outstanding balance, and the
 * next run's payslip deduction recovers it (crediting the account
 * back and applying the advance's recovered_amount). Posting dates
 * the journal the line's own date (period locks refuse a locked or
 * closed date) and matches the line to the journal's bank leg, so
 * the movement reconciles without residue.
 *
 * The advances account resolves from the Payroll module's config
 * (lazily created on existing charts, the BankChargeService
 * precedent). Cross-module by class existence: without the Payroll
 * module there is no employee to owe the advance, the service
 * refuses and the match screen hides the card. The match does NOT
 * teach the counterparty rules — an advance journal is a one-off
 * target.
 */
class EmployeeAdvanceService
{
    /** Journal (and idempotency) reference prefix, the XFER/PAYSET precedent. */
    public const REFERENCE_PREFIX = 'EMPADV-';

    /**
     * The sibling recorders' journal prefixes keyed to the same bank
     * line id — a line they already recorded refuses here, so a
     * re-classification after an unmatch can never move the bank
     * twice.
     */
    protected const FOREIGN_PREFIXES = ['XFER-', 'PAYSET-', 'BANKCHG-'];

    public function __construct(protected PeriodLockService $locks) {}

    /**
     * The Payroll module's staff, for the card's employee picker —
     * empty when Payroll is not enabled (its provider never merged
     * the config the guard keys on; classes stay autoloadable with
     * the module off, so class_exists alone would query a table that
     * may not exist), when no entity resolves, or while the advance
     * storage itself has not migrated (the card would offer a
     * posting that cannot complete). The card hides with it.
     *
     * @return Collection<int, Employee>
     */
    public function employees($entity)
    {
        if ($entity === null || ! $this->payrollAvailable() || ! $this->storageReady() || ! class_exists(Employee::class)) {
            return collect();
        }

        try {
            return Employee::query()
                ->where('entity_id', $entity->id)
                ->orderBy('name')
                ->get(['id', 'name']);
        } catch (\Throwable) {
            // Migration pending on this install — degrade like the
            // payment tiers do, never fail the match screen.
            return collect();
        }
    }

    /**
     * Whether the Payroll module is enabled — its config is merged
     * only when its provider boots (the PayrollLiabilityService
     * cross-module precedent).
     */
    protected function payrollAvailable(): bool
    {
        return config('payroll.accounts.employee_advances') !== null;
    }

    /**
     * Whether the advance storage has migrated on this install.
     */
    protected function storageReady(): bool
    {
        try {
            return Schema::hasTable('employee_advances');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The advances account, lazily created on existing charts so
     * installs predating this feature pick it up without reseeding —
     * the same code PayrollService resolves at posting time.
     */
    public function advancesAccount($entity): Account
    {
        $code = (int) config('payroll.accounts.employee_advances', 470);

        return Account::withoutGlobalScope(EntityScope::class)->firstOrCreate(
            ['entity_id' => $entity->id, 'code' => $code],
            [
                'account_type' => Account::RECEIVABLE,
                'name' => 'Employee Advances',
                'currency_id' => $entity->currency_id,
            ],
        );
    }

    /**
     * Post the advance behind a pending money-out bank line and match
     * the line to it: Dr Employee Advances / Cr bank, dated the line's
     * date, plus the tracked advance row the pay run will recover.
     * Throws InvalidArgumentException with a user-ready message on
     * any refusal; nothing posts on refusal.
     */
    public function record(BankTransaction $line, int $bankAccountId, int $employeeId, ?string $notes = null): BankTransaction
    {
        // User-facing: the controller flashes every refusal here onto
        // the match screen, so the messages ride the translator.
        if ($line->status !== BankTransaction::STATUS_PENDING) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_pending'));
        }

        if ($line->type !== BankTransaction::TYPE_DEBIT) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_debit'));
        }

        if (! class_exists(EmployeeAdvance::class) || ! $this->payrollAvailable() || ! $this->storageReady()) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_payroll'));
        }

        $entity = IfrsPosting::resolveEntity();
        if ($entity === null) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_entity'));
        }

        if ($line->currency !== $entity->currency?->currency_code) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_currency', [
                'line' => $line->currency,
                'books' => $entity->currency?->currency_code ?? '?',
            ]));
        }

        $amount = round(abs((float) $line->amount), 2);
        if ($amount < 0.005) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_amount'));
        }

        // EntityScope off, entity filtered explicitly — the scope
        // cannot resolve an entity for every caller (the
        // TaxReportController precedent).
        $bankAccount = Account::withoutGlobalScope(EntityScope::class)
            ->where('entity_id', $entity->id)
            ->whereKey($bankAccountId)
            ->first();
        if (! $bankAccount || $bankAccount->account_type !== Account::BANK) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_bank_account'));
        }

        $employee = Employee::query()
            ->where('entity_id', $entity->id)
            ->whereKey($employeeId)
            ->first();
        if (! $employee) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_employee'));
        }

        $date = Carbon::parse($line->transaction_date)->startOfDay();
        $this->assertDatePostable($date);

        return DB::transaction(function () use ($line, $entity, $bankAccount, $employee, $amount, $date, $notes) {
            // Authoritative pending check under the line's row lock: a
            // double-submit racing past the check above must not post
            // a second journal for the same line.
            $line = BankTransaction::whereKey($line->id)->lockForUpdate()->firstOrFail();
            if ($line->status !== BankTransaction::STATUS_PENDING) {
                throw new \InvalidArgumentException(__('reconciliation.advance.error_pending'));
            }

            // The journal this line needs may already be posted: an
            // unmatch returned the line to pending, but the movement —
            // the money the employee owes — never left the books.
            // Re-match it, never double-post.
            $leg = $this->existingAdvanceLeg($entity, $line, $bankAccount);

            $journal = null;
            if ($leg === null) {
                // A sibling recorder may hold the journal instead: the
                // same unmatch leaves a transfer, charge or liability
                // settlement alive, and re-classifying here would move
                // the bank twice. Reverse that journal first.
                $this->assertNoForeignRecorder($entity, $line);

                IfrsPosting::ensureReportingPeriod($date, $entity);

                $advances = $this->advancesAccount($entity);
                $narration = "Employee advance — {$employee->name} — {$line->description}";

                // The advance: Dr Employee Advances (main) / Cr bank.
                $journal = new JournalEntry([
                    'transaction_date' => IfrsPosting::transactionDate($date, $entity),
                    'account_id' => $advances->id,
                    'credited' => false,
                    'entity_id' => $entity->id,
                    // Carried explicitly: a non-bank main account would
                    // not default the currency.
                    'currency_id' => $entity->currency_id,
                    'narration' => $narration,
                    'reference' => self::REFERENCE_PREFIX.$line->id,
                ]);
                $journal->addLineItem(LineItem::create([
                    'account_id' => $bankAccount->id,
                    'amount' => $amount,
                    'quantity' => 1,
                    'entity_id' => $entity->id,
                ]));
                $journal->post();

                $leg = Ledger::where('transaction_id', $journal->id)
                    ->where('post_account', $bankAccount->id)
                    ->orderBy('id')
                    ->first();
                if ($leg === null) {
                    throw new \InvalidArgumentException(__('reconciliation.advance.error_bank_leg'));
                }
            }

            $linkNotes = ($notes ?? ($journal !== null
                ? 'Recorded as an employee advance'
                : 'Matched to the existing advance journal'))
                .' on '.now()->toDateTimeString();
            $line->update([
                'status' => BankTransaction::STATUS_MATCHED,
                'matched_transaction_id' => $leg->id,
                'matched_transaction_type' => 'ledger',
                'matched_at' => now(),
                'notes' => $line->notes ? $line->notes."\n".$linkNotes : $linkNotes,
            ]);

            // The tracked debt itself — one row per bank line, kept
            // across unmatch/re-match cycles (the firstOrNew is on
            // the bank line, the same anchor the journal's
            // idempotency reference uses). The employee never moves
            // once recorded: the debt belongs to who spent the money,
            // and re-assigning it here would carry their recoveries
            // onto someone else's balance.
            $advance = EmployeeAdvance::firstOrNew(['bank_transaction_id' => $line->id]);
            if ($advance->exists && (int) $advance->employee_id !== (int) $employee->id) {
                throw new \InvalidArgumentException(__('reconciliation.advance.error_reassignment', [
                    'name' => $advance->employee?->name,
                ]));
            }
            $advance->fill([
                'entity_id' => $entity->id,
                'employee_id' => $employee->id,
                'amount' => $amount,
                'description' => $notes ?? $line->description,
                'ifrs_journal_id' => $leg->transaction_id,
            ])->save();

            $details = $journal !== null
                ? $journal->narration
                : (string) Transaction::find($leg->transaction_id)?->narration;

            ReconciliationHistory::create([
                'bank_transaction_id' => $line->id,
                'action' => ReconciliationHistory::ACTION_MANUAL_MATCH,
                'status' => ReconciliationHistory::STATUS_SUCCESS,
                'linked_transaction_id' => $leg->id,
                'linked_transaction_type' => 'ledger',
                'details' => $details,
                'notes' => $notes,
                'user_id' => auth()->id(),
            ]);

            Log::info('Employee advance recorded from reconciliation', [
                'bank_transaction_id' => $line->id,
                'transaction_id' => $leg->transaction_id,
                'reused_journal' => $journal === null,
                'employee_id' => $employee->id,
                'bank_account' => $bankAccount->code,
                'amount' => $amount,
            ]);

            return $line;
        });
    }

    /**
     * The bank leg of this line's own earlier advance journal
     * (reference EMPADV-{line id}), when one exists — the re-record
     * after an unmatch re-matches instead of double-posting. Refuses
     * when the journal's bank leg is not the picked account (the
     * account was changed; silently re-posting would double-record).
     */
    protected function existingAdvanceLeg($entity, BankTransaction $line, Account $bankAccount): ?Ledger
    {
        $ownTransactionId = Transaction::withoutGlobalScope(EntityScope::class)
            ->where('entity_id', $entity->id)
            ->where('reference', self::REFERENCE_PREFIX.$line->id)
            ->value('id');
        if ($ownTransactionId === null) {
            return null;
        }

        $leg = Ledger::where('transaction_id', $ownTransactionId)
            ->where('post_account', $bankAccount->id)
            ->orderBy('id')
            ->first();

        if ($leg === null) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_own_account'));
        }

        return $leg;
    }

    /**
     * Refuse a line a sibling recorder already holds a live journal
     * for (transfer, payroll liability settlement, bank charge):
     * unmatch returns the line to pending without removing that
     * journal, and recording an advance over it would move the bank
     * twice while the first classification's legs linger
     * unreconciled. Split journals extend the base reference (-2,
     * -3...), and a journal carrying its -REV reversal mirror is
     * dead — the books no longer hold it, so the line is free.
     */
    protected function assertNoForeignRecorder($entity, BankTransaction $line): void
    {
        $references = Transaction::withoutGlobalScope(EntityScope::class)
            ->where('entity_id', $entity->id)
            ->where(function ($query) use ($line) {
                foreach (self::FOREIGN_PREFIXES as $prefix) {
                    $base = $prefix.$line->id;
                    $query->orWhere(function ($q) use ($base) {
                        $q->where('reference', $base)
                            ->orWhere('reference', 'like', $base.'-%');
                    });
                }
            })
            ->pluck('reference');

        $live = $references
            ->reject(fn (string $reference) => str_ends_with($reference, '-REV'))
            ->reject(fn (string $reference) => $references->contains($reference.'-REV'));

        if ($live->isNotEmpty()) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_recorded_elsewhere', [
                'reference' => $live->first(),
            ]));
        }
    }

    /**
     * Refuse posting into a locked app period or a closed IFRS year —
     * the same guards the other journal-posting services apply.
     */
    protected function assertDatePostable(Carbon $date): void
    {
        if ($this->locks->isDateLocked($date)) {
            throw new \InvalidArgumentException(__('reconciliation.advance.error_locked', [
                'date' => $date->toDateString(),
            ]));
        }

        $entity = IfrsPosting::resolveEntity();
        if ($entity !== null && $this->locks->isDateBlocked($date, $entity)) {
            throw new \InvalidArgumentException(
                $this->locks->dateBlockedMessage($date, $entity)
                ?? __('reconciliation.advance.error_closed', ['date' => $date->toDateString()])
            );
        }
    }
}
