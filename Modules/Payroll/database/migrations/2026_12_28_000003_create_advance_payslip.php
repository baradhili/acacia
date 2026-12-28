<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The exact record of which run recovered what: one row per (advance,
 * payslip) allocation, amount applied by that payslip's deduction.
 * Reversal releases exactly these rows — never a payslip's whole
 * deduction, which can exceed what the run actually allocated (a
 * hand-typed deduction with no advance behind it) and would strip a
 * later run's recovery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advance_payslip', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advance_id')->constrained('employee_advances')->cascadeOnDelete();
            $table->foreignId('payslip_id')->constrained('payslips')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->unique(['advance_id', 'payslip_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advance_payslip');
    }
};
