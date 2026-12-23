<?php

/**
 * Reconciliation module configuration: the accounts bank interest
 * and fees post to from the match screen. Both resolve per entity at
 * posting time; the fee account is lazily created on existing charts
 * (the Funds Introduced precedent).
 */

return [

    'accounts' => [
        // Interest the bank pays on the account — income, not a
        // client receipt. 4510 is the seeded Interest Income account.
        'interest_income' => env('RECONCILIATION_INTEREST_INCOME_ACCOUNT_CODE', 4510),

        // Account-keeping and transaction fees the bank charges.
        'bank_fees' => env('RECONCILIATION_BANK_FEES_ACCOUNT_CODE', 5950),
    ],
    // How many days around the bank line's date the match screen's
    // reference/name search looks (the amount-close browse stays a
    // fixed ±14). Named env key — a bare RECONCILIATION would read as
    // a master switch.
    'search_window' => env('RECONCILIATION_SEARCH_WINDOW', 120),

];
