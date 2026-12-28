<?php

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One allocation row — how much of an advance one payslip's
 * deduction applied. Written FIFO when a run processes, deleted (and
 * given back) when that run reverses, so a reversal releases exactly
 * what its run recovered — never a payslip's whole deduction, which
 * can exceed what the run actually allocated.
 */
class AdvanceApplication extends Model
{
    /** No timestamps — the payslip's run carries processed_at. */
    public $timestamps = false;

    /** The migration's name — not the class's plural. */
    protected $table = 'advance_payslip';

    protected $fillable = [
        'advance_id',
        'payslip_id',
        'amount',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function advance(): BelongsTo
    {
        return $this->belongsTo(EmployeeAdvance::class, 'advance_id');
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(Payslip::class);
    }
}
