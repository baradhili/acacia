<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The payslip deduction: a post-tax recovery taken out of net pay —
 * an employee advance being paid back, say. Gross (and therefore
 * PAYG and super) is untouched; net_pay becomes gross − PAYG −
 * deduction, and the run's accrual journal credits Employee Advances
 * with the run's deductions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->decimal('deduction', 12, 2)->default(0)->after('super');
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->dropColumn('deduction');
        });
    }
};
