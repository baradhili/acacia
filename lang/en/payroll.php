<?php

// Payroll module strings — new strings only; the module's legacy
// hard-coded strings convert to keys as their screens are touched
// (the translation policy in AGENTS.md). en is the complete base;
// en_AU overrides only the keys that differ in Australian English
// — none here.
return [

    // The wage report (Reports menu), the per-payee report the payee
    // view renders, and the owed figures the payee list carries.
    'reports' => [

        // Navigation and the payee list / payee view
        'nav' => 'Wage Payments (Payroll)',
        'owed_column' => 'Tax & super owed',
        'owed_note' => 'Owed is what is still to remit on each payee\'s behalf as at today. Remittances are recorded against the whole liability account, so the settled amount is applied to the oldest pay days first — the payee\'s view shows the pay runs behind their figure and the basis in full.',
        'owed_payg' => 'PAYG to remit',
        'owed_super' => 'Super to pay',

        // Shared by both reports
        'financial_year' => 'Financial year',
        'fy_option' => 'FY :year (:start – :end)',
        'show' => 'Show',
        'payg' => 'PAYG',
        'super' => 'Super',
        'pay_day' => 'Pay day',
        'pay_run' => 'Pay run',
        'hours' => 'Hours',
        'gross' => 'Gross',
        'payg_withheld' => 'PAYG withheld',
        'net_paid' => 'Net paid',
        'total' => 'Total',
        'owed_basis' => 'Remittances are recorded against the whole liability account — a BAS settlement, or a payroll liability payment from the bank feed — never against one payee. The account\'s settled amount is applied to the oldest pay days first, so a payee\'s figure is the part of their withheld PAYG and accrued super that no remittance has covered yet, and the payees always add up to what the balance sheet shows.',
        'processed_only' => 'Only processed pay runs are counted: a draft run has not been paid and has posted nothing.',

        // The per-payee report on the payee view
        'owed_title' => 'Tax and super still owed',
        'as_at' => 'as at :date',
        'owed_payg_tile' => 'PAYG withheld — still to remit',
        'owed_super_tile' => 'Super — still to pay',
        'outstanding_title' => 'The pay runs behind it',
        'payg_outstanding' => 'PAYG still to remit',
        'super_outstanding' => 'Super still to pay',
        'nothing_outstanding' => 'Nothing outstanding — the PAYG withheld and super accrued on this payee\'s processed runs has all been remitted.',
        'entity_position' => 'Across all payees the entity still owes :payg of PAYG and :super of super.',
        'credit_payg' => 'The PAYG withholding account is over-remitted by :amount — a refund is due from the ATO.',
        'credit_super' => 'The super payable account is over-remitted by :amount — a refund is due from a super fund.',
        'unattributed' => ':amount of the :account balance did not come from payroll accruals (an opening balance or a manual journal) and is not attributed to any payee.',
        'account_payg' => 'PAYG withholding account',
        'account_super' => 'super payable account',
        'missing_account' => 'The :account (code :code) is not in the chart of accounts, so nothing is treated as remitted and every accrual shows as owed.',
        'payments_title' => 'Wage payments',
        'no_payments' => 'No wage payments in this financial year.',

        // The entity-wide report
        'title' => 'Wage payments',
        'intro' => 'Every payee\'s wages for the financial year, beside the tax and super still to remit on their behalf. Each payee drills into their view, where their own report renders.',
        'staff' => 'Staff',
        'no_rows' => 'No payee was paid in this financial year, and nothing is owed on any payee\'s behalf.',

        // Pay frequencies as the reports label a pay run
        'frequencies' => [
            'weekly' => 'Weekly',
            'fortnightly' => 'Fortnightly',
            'monthly' => 'Monthly',
            'quarterly' => 'Quarterly',
        ],
    ],

    // The pay run screen — new strings only (the screen's legacy
    // labels stay hard-coded until the screen converts wholesale).
    'runs' => [
        'deduction' => 'Deduction',
        'deduction_label' => 'Deduction (advance recovery)',
        'deduction_placeholder' => 'blank recovers what they owe; 0 postpones',
        'outstanding_advances' => 'Outstanding advances: :list. Payslips created now pick them up automatically (an older payslip picks up a newly recorded advance at processing); enter 0 to postpone, or resubmit the payslip to change the amount.',
        'advance_summary' => ':name owes :amount',
        'on_run_option' => 'on this run, resubmit to update',
        'no_staff' => 'No active staff members exist yet — add payees first.',
        'error_deduction_net' => 'The deduction exceeds net pay — a payslip cannot pay out negative net.',
        'error_foreign_payslip' => 'That payslip belongs to a different pay run.',
        'error_stale_cycle' => 'This pay run was reprocessed since you loaded it — review the current run and reverse again.',
    ],

    // The employee master-data screens — new strings only.
    'employees' => [
        'error_advance_delete' => 'This payee has an outstanding advance to pay back — recover it from a pay run (or record its repayment) before deleting.',
    ],
];
