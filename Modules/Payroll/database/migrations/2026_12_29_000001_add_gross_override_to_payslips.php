<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The payslip's explicit gross override, when one was given — the
 * amount the payslip was built on instead of the basis default.
 * Stored so a resubmit that leaves the field blank can keep paying
 * the overridden figure: without the column an override is
 * indistinguishable from the default after the fact, and a
 * deduction-only resubmit would silently revert the gross to the
 * salary/rate default (and so change what the run pays). Null when
 * the payslip never had an override.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->decimal('gross_override', 12, 2)->nullable()->after('gross');
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->dropColumn('gross_override');
        });
    }
};
