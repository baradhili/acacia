<?php

// Reconciliation screen strings: the bank-vs-books cash check, the
// statement import screen (Oct 2026) and the manual match screen's
// search guidance (Dec 2026). en is the complete base; en_AU overrides
// only keys that differ in Australian English — none here.
return [

    // Unexpected failures on the record-action endpoints (settle a
    // liability, record a charge, record a transfer): the user sees
    // this generic flash while the real exception goes to the log —
    // only the services' InvalidArgumentException refusals carry
    // user-facing wording of their own.
    'action_failed' => 'The action could not be completed — the error has been logged.',

    'index' => [
        'intro' => 'Import a bank statement — CSV, MT940 or camt.053 XML, the format is detected automatically — then match each movement against invoices, payments and bills.',
        'empty_pending' => 'Nothing pending — import a statement to bring in new bank movements.',
    ],

    'cash_check' => [
        'title' => 'Cash basis check — bank vs books',
        'intro' => 'This is a cash-basis system: the bank accounts are the books\' source of truth for cash. The gap below compares what the imported feed says the bank actually holds against what the ledger says it should hold.',

        'books_heading' => 'Expected cash (the books)',
        'books_total' => 'Total expected cash',
        'bank_heading' => 'Actual bank balance (the feed)',
        'bank_lines' => ':count lines, latest :date',
        'bank_basis_statement' => ':format statement balance, closed :date, + :count later line(s)',
        'bank_basis_running' => 'running sum of imported lines — no statement balances imported',
        'not_compared' => 'not compared — books are :currency',
        'no_feed' => 'No statement imported yet — import a statement (CSV, MT940 or camt.053 XML) to compare the actual balance.',
        'no_books' => 'No bank accounts in the ledger — nothing to compare the feed against.',

        'gap_label' => 'Gap (bank minus books)',
        'gap_bank_ahead' => 'The bank holds more than the books record.',
        'gap_books_ahead' => 'The books claim more than the bank holds.',
        'gap_zero' => 'The books and the bank agree.',

        'component_bank' => 'Bank lines not matched yet (pending + ignored)',
        'component_books' => 'Book movements not on the statement',
        'component_residual' => 'Other timing differences',

        'caveat' => 'The actual balance comes from the latest imported statement balance (its closing balance plus any later lines) when the feed carries one — MT940 and camt.053 do — and otherwise from the running sum of every imported line, which is only as complete as the import: a feed that starts after the account opened understates it, and a feed that covers only some of the bank accounts (the Wise feed against a multi-account chart, say) leaves the rest inside the gap\'s residual. Lines in other currencies are listed but never netted against the :currency books.',
    ],

    'import' => [
        'title' => 'Import bank statement',
        'back' => 'Back to reconciliation',
        'heading' => 'Upload statement file',
        'upload_label' => 'Upload a file',
        'drop_hint' => 'or drag and drop',
        'file_hint' => 'Wise CSV export, MT940 or camt.053 XML — files up to 10MB, format detected automatically',
        'formats_title' => 'Accepted formats',
        'formats_body' => 'Any Wise statement download of this account: the transactions CSV export (transaction-history.csv or the older statement export), the MT940 statement, or the camt.053 XML report. Already-imported rows and non-completed movements (e.g. refunds) are skipped automatically, so re-uploading the same file — or the same period in a different format — is safe.',
        'recommended_title' => 'Recommended format',
        'recommended_first' => 'First import here: choose XML (CAMT.053) from Wise\'s export menu — the richest format, and the only one carrying the opening/closing balances that anchor the bank-vs-books cash check.',
        'recommended_last' => 'You last imported :format on :when — export the same format again. Mixing formats is safe (already-imported rows dedupe), but staying with one keeps the statement balances flowing.',
        'unsupported_note' => 'Wise also offers PDF, XLSX (Excel) and QIF downloads — none of those can be imported here (no parser for them; QIF targets personal-finance tools). Re-export as CSV, XML (CAMT.053) or MT940.',
        'fee_note' => 'Card fees arrive as separate "Wise Charges for: CARD-…" lines in the CAMT.053 and MT940 statements — clear each with the Bank fees card on the match screen, not against the payment it belongs to.',
        'cancel' => 'Cancel',
        'submit' => 'Import statement',

        'imported' => 'Imported :count statement lines (:format)',
        'skipped' => ', skipped :count (already imported or not completed movements)',
        'first_issue' => '. First issue: :issue',
        'format_changed' => '. Note: your last import was :was, this one is :is — already-imported rows were skipped either way.',
        'error_unreadable' => 'Cannot open file',
        'error_unrecognised' => 'Unrecognised statement format — export a statement from Wise (CSV, MT940 or camt.053 XML) and try again.',
        'duplicate_card' => ':source_id: skipped (duplicate of line :id — the same card movement restated in another Wise format)',
    ],

    'match' => [
        'search_label' => 'Search by reference or name (any amount, ±:days days)',
        'browse_hint' => 'Amount-close payments within ±:days days of the bank date — :direction — plus unreconciled ledger movements (reversals, direct postings) with no payment behind them.',
        'browse_direction_in' => 'client payments received',
        'browse_direction_out' => 'supplier payments and employee reimbursements made',
        'empty_browse' => 'No amount-close candidates within ±:days days — try the search, or match by id below.',
        'empty_search' => 'Nothing matches ":q" within ±:days days — try another term, or match by id below.',

        'reconciled_title' => 'Already reconciled',
        'reconciled_intro' => 'These records match your search, but another bank line has already reconciled them — a payment reconciles once. If the claiming line looks like a duplicate import, unmatch it there first.',
        'reconciled_claimed_by' => 'Reconciled by',
        'reconciled_badge' => 'Bank line #:id',
        'reconciled_matched_at' => 'matched :date',

        'error_not_found' => 'Could not match to :type #:id — no such record exists.',
        'error_bank_line_matched' => 'This bank line is already matched — unmatch it first.',
        'error_target_reconciled' => ':type #:id is already reconciled by bank line #:claim — open that line on the reconciliation screen and unmatch it if this one is the true movement.',
        'error_generic' => 'Could not match to :type #:id.',
    ],

    'interest_fees' => [
        'fee_title' => 'Record as bank fees',
        'fee_intro' => 'The bank\'s own charges — account-keeping and transaction fees. The journal (Dr bank fees / Cr bank) is dated the bank line\'s date and this line matches to it: an expense, never the equity the transfer card would book.',
        'interest_title' => 'Record as bank interest earned',
        'interest_intro' => 'Interest the bank pays on the account. The journal (Dr bank / Cr interest income) is dated the bank line\'s date and this line matches to it: income, never the equity the transfer card would book.',
        'fee_bank_account' => 'From bank account',
        'interest_bank_account' => 'Into bank account',
        'notes' => 'Notes (optional)',
        'notes_placeholder' => 'e.g. monthly account-keeping fee',
        'fee_submit' => 'Post fees and match',
        'interest_submit' => 'Post interest and match',
        'posted' => 'Bank charge posted and matched — the books now hold the movement.',
        'error_recorded_elsewhere' => 'This line already has a recorded journal (:reference — unmatching does not remove it). Reverse that journal first, or match the line back to it.',
    ],

    'transfer' => [
        'title' => 'Record as a transfer or funds movement',
        'intro' => 'For your own money moving: between two bank accounts in the books (a bank-to-bank journal), or in from / out to an account the books don\'t track (funds introduced or withdrawn — an equity movement, never income, so nothing touches revenue, expenses or GST). Payment-limit splits each record their own line. The journal is dated the bank line\'s date and this line matches to it.',

        'account_in' => 'Into bank account',
        'account_out' => 'From bank account',
        'source' => 'Source',
        'destination' => 'Destination',
        'external_option' => 'External account (not in the books)',
        'notes' => 'Notes (optional)',
        'notes_placeholder' => 'e.g. transfer to top up the account, split by payment limits',
        'submit' => 'Post transfer and match',

        // Reversing a posted transfer journal from the
        // unreconciled-movements panel (wrong accounts or amount):
        // the -REV mirror undoes the books side, the matched bank
        // line returns to pending for the corrected re-record.
        'reverse' => 'Reverse',
        'reverse_confirm' => 'Reverse this transfer journal? A mirror entry undoes it in the books, and any bank line matched to it returns to pending so the movement can be recorded again.',
        'reversed' => 'Transfer journal reversed — the books no longer hold the movement; the bank line is pending again.',
        'error_recorded_elsewhere' => 'This line already has a recorded journal (:reference — unmatching does not remove it). Reverse that journal first, or match the line back to it.',
    ],

    'settlement' => [
        'title' => 'Record as a payroll liability payment',
        'intro' => 'For the money that leaves the bank after a pay run: the super or PAYG-withholding payment that settles what the run\'s accrual journals credited but never paid. A combined BAS payment nets the whole quarter on the BAS settlement screen instead. The journal (Dr liability / Cr bank) is dated the bank line\'s date and this line matches to it.',

        'bank_account' => 'From bank account',
        'payable_account' => 'Liability settled',
        'notes' => 'Notes (optional)',
        'notes_placeholder' => 'e.g. September quarter super for run 1',
        'submit' => 'Post settlement and match',
        'posted' => 'Settlement posted and matched — the books now hold the movement.',

        'refund_title' => 'Record as a payroll liability refund',
        'refund_intro' => 'For money coming back from the ATO or a super fund — an over-remitted instalment returned. The journal (Dr bank / Cr the liability) is dated the bank line\'s date and this line matches to it, restoring the liability — never Funds Introduced equity.',
        'refund_bank_account' => 'Into bank account',
        'refund_submit' => 'Post refund and match',
        'error_recorded_elsewhere' => 'This line already has a recorded journal (:reference — unmatching does not remove it). Reverse that journal first, or match the line back to it.',
    ],

    // The employee-advance card on the match screen: a personal spend
    // the business account paid, booked as a debt the staff member
    // owes and recovered from their next pay run.
    'advance' => [
        'title' => 'Record as an employee advance',
        'intro' => 'For a personal spend that landed on the business account — money the employee now owes. The journal (Dr Employee Advances / Cr bank) is dated the bank line\'s date and this line matches to it; the pay run screen shows the outstanding balance, and a payslip deduction on the next run recovers it.',
        'employee' => 'Employee',
        'bank_account' => 'From bank account',
        'notes' => 'Notes (optional)',
        'notes_placeholder' => 'e.g. personal card spend 6 Oct — recovering next pay run',
        'submit' => 'Post advance and match',
        'posted' => 'Advance posted and matched — the debt shows on the next pay run, recovered by a payslip deduction.',

        // Refusals the controller flashes onto the match screen.
        'error_pending' => 'Only a pending bank line can record an employee advance.',
        'error_debit' => 'Only a money-out line can record an employee advance — money the bank paid out on the employee\'s behalf.',
        'error_payroll' => 'The Payroll module (and its advance storage) is required to track employee advances.',
        'error_entity' => 'No IFRS entity is configured.',
        'error_currency' => 'The line is in :line but the books are kept in :books — advance journals only post in the entity\'s currency.',
        'error_amount' => 'The line has no amount to record.',
        'error_bank_account' => 'Pick a bank account from the chart of accounts.',
        'error_employee' => 'Pick an employee from this entity\'s payroll.',
        'error_locked' => 'The advance date falls in a locked period (:date).',
        'error_closed' => 'The advance date falls in a closed financial year (:date).',
        'error_bank_leg' => 'The advance journal posted without a bank leg — nothing to reconcile against.',
        'error_own_account' => 'This line already posted an advance journal (unmatching does not remove it) — match to its own bank account, or reverse the journal first.',
        'error_recorded_elsewhere' => 'This line already has a recorded journal (:reference — unmatching does not remove it). Reverse that journal first, or match the line back to it.',
        'error_reassignment' => 'This line\'s advance already belongs to :name, and a recorded debt cannot be re-assigned from the match screen — re-record it under their name.',
    ],

];
