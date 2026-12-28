<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the payslip's deduction came from the auto default (the
 * employee's outstanding advances) rather than an explicit amount.
 * Processing revalidates the auto ones — an advance recorded after
 * the payslip was created still flows onto the run — while an
 * explicit amount (0 included: the deliberate postponement) is used
 * exactly as given, never adjusted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->boolean('deduction_auto')->default(false)->after('deduction');
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->dropColumn('deduction_auto');
        });
    }
};
