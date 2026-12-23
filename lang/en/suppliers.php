<?php

// Suppliers — strings for the per-supplier transactions panel and full
// listing per the translation policy (the legacy hard-coded supplier
// strings convert as their screens are touched; en is the complete
// base, en_AU overrides only differing keys — none differ yet).
return [
    'transactions' => [
        'title' => 'Transactions',
        'view_all' => 'View all →',
        'back' => 'Back to Supplier',
        'date' => 'Date',
        'type' => 'Type',
        'number' => 'Number',
        'amount' => 'Amount',
        'status' => 'Status',
        'bill' => 'Bill',
        'payment' => 'Payment',
        'none' => 'No transactions yet.',
        'index_action' => 'Transactions',
        // Both document enums — the union's status column carries bills
        // and payments, so one map labels them all.
        'statuses' => [
            // Bills
            'draft' => 'Draft',
            'open' => 'Open',
            'partially_paid' => 'Partially Paid',
            'paid' => 'Paid',
            'overdue' => 'Overdue',
            'cancelled' => 'Cancelled',
            // Payments
            'pending' => 'Pending',
            'completed' => 'Completed',
            'void' => 'Void',
        ],
    ],
];
