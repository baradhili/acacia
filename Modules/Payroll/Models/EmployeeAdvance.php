<?php

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money the business paid on an employee's behalf — typically a
 * personal spend that landed on the company card — recorded from the
 * reconciliation match screen (Dr Employee Advances / Cr bank, the
 * bank line matched to the journal's bank leg) and recovered through
 * pay run payslip deductions. recovered_amount carries how much the
 * FIFO allocation has applied so far, so one advance can be paid
 * back across several runs; reversing a run gives its deductions
 * back. The outstanding balance is the difference. ifrs_account_id
 * pins the receivable account the advance posted to: recovery legs
 * credit it back there, never wherever a later config change points.
 */
class EmployeeAdvance extends Model
{
    protected $fillable = [
        'entity_id',
        'employee_id',
        'amount',
        'recovered_amount',
        'description',
        'bank_transaction_id',
        'ifrs_journal_id',
        'ifrs_account_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'recovered_amount' => 'decimal:2',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Advances some balance is still owed on.
     */
    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereColumn('recovered_amount', '<', 'amount');
    }

    public function outstandingAmount(): float
    {
        return round((float) $this->amount - (float) $this->recovered_amount, 2);
    }

    public function isOutstanding(): bool
    {
        return $this->outstandingAmount() >= 0.005;
    }
}
