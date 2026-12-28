<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff advances: money the business paid on an employee's behalf —
 * typically a personal spend that landed on the company card — booked
 * Dr Employee Advances / Cr Bank from the reconciliation match screen
 * and recovered through pay run payslip deductions. recovered_amount
 * is the running total a run's FIFO allocation has applied (and a
 * reversal gives back), so an advance can be recovered across
 * several runs; outstanding is the difference. The bank line and
 * journal stay linked for the audit trail after recovery. The
 * employee FK restricts (never cascades): the debt is the employee's,
 * and deleting the payee must not retire it silently — the employee
 * screen refuses the deletion while any advance exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained('ifrs_entities')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            // How much pay-run deductions have applied back so far.
            $table->decimal('recovered_amount', 12, 2)->default(0);
            // Text: the match screen's notes (the usual description)
            // accept up to 500 characters.
            $table->text('description')->nullable();
            $table->unsignedBigInteger('bank_transaction_id')->nullable();
            $table->foreign('bank_transaction_id')->references('id')->on('bank_transactions')->nullOnDelete();
            $table->unsignedBigInteger('ifrs_journal_id')->nullable();
            // The receivable account the advance journal debited —
            // recovery legs credit back HERE, never wherever a later
            // config change points, so an override mid-flight cannot
            // mark the debt recovered while its receivable lingers.
            $table->unsignedBigInteger('ifrs_account_id')->nullable();
            $table->timestamps();
            $table->index('employee_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_advances');
    }
};
