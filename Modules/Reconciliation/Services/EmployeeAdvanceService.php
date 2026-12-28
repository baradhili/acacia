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

    public function __construct(protected PeriodLockService $locks) {}

    /**
     * The Payroll module's staff, for the card's employee picker —
     * empty when Payroll is not enabled (its provider never merged
     * the config the guard keys on; classes stay autoloadable with
     * the module off, so class_exists alone would query a table that
     * may not exist), when no entity resolves, or while its tables
     * are still migrating. The card hides with it.
     *
     * @return Collection<int, Employee>
     */
    public function employees($entity)
    {
        if ($entity === null || ! $this->payrollAvailable() || ! class_exists(Employee::class)) {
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
        if ($line->status !== BankTransaction::STATUS_PENDING) {
            throw new \InvalidArgumentException('Only a pending bank line can record an employee advance.');
        }

        if ($line->type !== BankTransaction::TYPE_DEBIT) {
            throw new \InvalidArgumentException('Only a money-out line can record an employee advance — money the bank paid out on the employee\'s behalf.');
        }

        if (! class_exists(EmployeeAdvance::class) || ! $this->payrollAvailable()) {
            throw new \InvalidArgumentException('The Payroll module is required to track employee advances.');
        }

        $entity = IfrsPosting::resolveEntity();
        if ($entity === null) {
            throw new \InvalidArgumentException('No IFRS entity is configured.');
        }

        if ($line->currency !== $entity->currency?->currency_code) {
            throw new \InvalidArgumentException(
                "The line is in {$line->currency} but the books are kept in ".($entity->currency?->currency_code ?? '?')
                .' — advance journals only post in the entity\'s currency.'
            );
        }

        $amount = round(abs((float) $line->amount), 2);
        if ($amount < 0.005) {
            throw new \InvalidArgumentException('The line has no amount to record.');
        }

        // EntityScope off, entity filtered explicitly — the scope
        // cannot resolve an entity for every caller (the
        // TaxReportController precedent).
        $bankAccount = Account::withoutGlobalScope(EntityScope::class)
            ->where('entity_id', $entity->id)
            ->whereKey($bankAccountId)
            ->first();
        if (! $bankAccount || $bankAccount->account_type !== Account::BANK) {
            throw new \InvalidArgumentException('Pick a bank account from the chart of accounts.');
        }

        $employee = Employee::query()
            ->where('entity_id', $entity->id)
            ->whereKey($employeeId)
            ->first();
        if (! $employee) {
            throw new \InvalidArgumentException('Pick an employee from this entity\'s payroll.');
        }

        $date = Carbon::parse($line->transaction_date)->startOfDay();
        $this->assertDatePostable($date);

        return DB::transaction(function () use ($line, $entity, $bankAccount, $employee, $amount, $date, $notes) {
            // Authoritative pending check under the line's row lock: a
            // double-submit racing past the check above must not post
            // a second journal for the same line.
            $line = BankTransaction::whereKey($line->id)->lockForUpdate()->firstOrFail();
            if ($line->status !== BankTransaction::STATUS_PENDING) {
                throw new \InvalidArgumentException('Only a pending bank line can record an employee advance.');
            }

            // The journal this line needs may already be posted: an
            // unmatch returned the line to pending, but the movement —
            // the money the employee owes — never left the books.
            // Re-match it, never double-post.
            $leg = $this->existingAdvanceLeg($entity, $line, $bankAccount);

            $journal = null;
            if ($leg === null) {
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
                    throw new \InvalidArgumentException('The advance journal posted without a bank leg — nothing to reconcile against.');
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
                throw new \InvalidArgumentException(
                    "This line's advance already belongs to {$advance->employee?->name}, and a recorded debt cannot be re-assigned from the match screen — re-record it under their name."
                );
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
            throw new \InvalidArgumentException(
                'This line already posted an advance journal (unmatching does not remove it) — match to its own bank account, or reverse the journal first.'
            );
        }

        return $leg;
    }

    /**
     * Refuse posting into a locked app period or a closed IFRS year —
     * the same guards the other journal-posting services apply.
     */
    protected function assertDatePostable(Carbon $date): void
    {
        if ($this->locks->isDateLocked($date)) {
            throw new \InvalidArgumentException("The advance date falls in a locked period ({$date->toDateString()}).");
        }

        $entity = IfrsPosting::resolveEntity();
        if ($entity !== null && $this->locks->isDateBlocked($date, $entity)) {
            throw new \InvalidArgumentException(
                $this->locks->dateBlockedMessage($date, $entity)
                ?? "The advance date falls in a closed financial year ({$date->toDateString()})."
            );
        }
    }
}
