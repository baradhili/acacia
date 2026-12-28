@extends('layouts.app')
@section('title', 'Match Bank Transaction')
@section('content')

    <div class="mb-6 flex justify-between items-center">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">Match Bank Transaction</h1>
            <p class="text-sm text-gray-500 mt-1">
                Pick what this bank movement corresponds to — the match is remembered per payer/payee
                so future lines from the same counterparty can auto-match.
            </p>
        </div>
        <a href="{{ route('reconciliation.index') }}"
            class="px-4 py-2 bg-gray-200 text-gray-700 rounded-md hover:bg-gray-300 text-sm">Back to reconciliation</a>
    </div>

    @if (session('error'))
        <div class="mb-4 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg">
            {{ session('error') }}
        </div>
    @endif
    @if ($errors->any())
        <div class="mb-4 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg">
            {{ $errors->first() }}
        </div>
    @endif

    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <div class="flex flex-wrap items-baseline justify-between gap-4">
            <div>
                <p class="text-sm font-medium text-gray-500">
                    {{ $transaction->transaction_date?->format('d M Y') }} ·
                    <span class="{{ $transaction->amount < 0 ? 'text-red-600' : 'text-green-700' }}">
                        {{ $transaction->amount < 0 ? '-' : '' }}${{ number_format(abs((float) $transaction->amount), 2) }} {{ $transaction->currency }}
                    </span>
                </p>
                <p class="text-gray-900 mt-1">{{ $transaction->description }}</p>
                <p class="text-sm text-gray-500 mt-1">
                    {{ $transaction->payer_name ?? $transaction->payee_name ?? '—' }}
                    @if ($transaction->reference) · reference {{ $transaction->reference }} @endif
                </p>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-lg shadow overflow-hidden mb-6">
        <div class="px-4 py-3 border-b border-gray-200 flex flex-wrap justify-between items-center gap-3">
            <h2 class="text-lg font-semibold text-gray-800">Candidates</h2>
            <form method="GET" class="flex items-end gap-2">
                <div>
                    <label for="q" class="block text-xs font-medium text-gray-500 mb-1">
                        {{ __('reconciliation.match.search_label', ['days' => $searchDays]) }}
                    </label>
                    <input type="text" name="q" id="q" value="{{ $search }}" maxlength="100"
                        placeholder="e.g. PAY-2026-0001, Acme, AWS"
                        class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                </div>
                <button type="submit"
                    class="px-3 py-2 bg-slate-600 text-white text-sm rounded-md hover:bg-slate-700 shrink-0">Search</button>
            </form>
        </div>

        @if ($search === '')
            <p class="px-4 py-2 text-xs text-gray-500 bg-gray-50 border-b border-gray-100">
                {{ __('reconciliation.match.browse_hint', [
                    'days' => $browseDays,
                    'direction' => $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_CREDIT
                        ? __('reconciliation.match.browse_direction_in')
                        : __('reconciliation.match.browse_direction_out'),
                ]) }}
            </p>
        @endif

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Reference</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Counterparty</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Amount</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-200">
                    @forelse ($candidates as $candidate)
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3">
                                <span class="px-2 py-0.5 text-xs font-medium rounded-full bg-indigo-100 text-indigo-800">
                                    {{ [
                                        'bill_payment' => 'Supplier payment',
                                        'reimbursement_payment' => 'Employee reimbursement',
                                    ][$candidate['type']] ?? ucfirst($candidate['type']) }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-900">{{ $candidate['reference'] }}</td>
                            <td class="px-4 py-3 text-sm text-gray-600">
                                {{ $candidate['client'] ?? $candidate['supplier'] ?? $candidate['employee'] ?? $candidate['account'] ?? '—' }}
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-600 whitespace-nowrap">
                                {{ \Carbon\Carbon::parse($candidate['date'])->format('d M Y') }}
                            </td>
                            <td class="px-4 py-3 text-sm text-right whitespace-nowrap {{ abs((float) $candidate['amount']) === abs((float) $transaction->amount) ? 'text-gray-900' : 'text-amber-700 font-medium' }}">
                                ${{ number_format(abs((float) $candidate['amount']), 2) }}
                                @if (abs((float) $candidate['amount']) !== abs((float) $transaction->amount))
                                    <span class="block text-xs font-normal text-gray-400">differs from bank line</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                <form action="{{ route('reconciliation.match.store', $transaction) }}" method="POST" class="inline">
                                    @csrf
                                    <input type="hidden" name="type" value="{{ $candidate['type'] }}">
                                    <input type="hidden" name="target_id" value="{{ $candidate['id'] }}">
                                    <button class="text-indigo-600 hover:text-indigo-800 text-sm font-medium">Match</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-6 text-sm text-gray-500">
                                @if ($search === '')
                                    {{ __('reconciliation.match.empty_browse', ['days' => $browseDays]) }}
                                @else
                                    {{ __('reconciliation.match.empty_search', ['days' => $searchDays, 'q' => $search]) }}
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($search !== '' && $reconciledCandidates->isNotEmpty())
        <div class="bg-white rounded-lg shadow overflow-hidden mb-6">
            <div class="px-4 py-3 border-b border-gray-200">
                <h2 class="text-lg font-semibold text-gray-800">{{ __('reconciliation.match.reconciled_title') }}</h2>
                <p class="text-xs text-gray-500 mt-1">{{ __('reconciliation.match.reconciled_intro') }}</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Reference</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Counterparty</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Amount</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('reconciliation.match.reconciled_claimed_by') }}</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        @foreach ($reconciledCandidates as $candidate)
                            <tr class="bg-gray-50/50">
                                <td class="px-4 py-3">
                                    <span class="px-2 py-0.5 text-xs font-medium rounded-full bg-gray-100 text-gray-500">
                                        {{ [
                                            'bill_payment' => 'Supplier payment',
                                            'reimbursement_payment' => 'Employee reimbursement',
                                        ][$candidate['type']] ?? ucfirst($candidate['type']) }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-sm text-gray-500">{{ $candidate['reference'] }}</td>
                                <td class="px-4 py-3 text-sm text-gray-500">{{ $candidate['counterparty'] ?? '—' }}</td>
                                <td class="px-4 py-3 text-sm text-gray-500 whitespace-nowrap">
                                    {{ \Carbon\Carbon::parse($candidate['date'])->format('d M Y') }}
                                </td>
                                <td class="px-4 py-3 text-sm text-right whitespace-nowrap text-gray-500">
                                    ${{ number_format(abs((float) $candidate['amount']), 2) }}
                                </td>
                                <td class="px-4 py-3 text-sm text-gray-500">
                                    <span class="px-2 py-0.5 text-xs font-medium rounded-full bg-amber-100 text-amber-800">
                                        {{ __('reconciliation.match.reconciled_badge', ['id' => $candidate['claim_id']]) }}
                                    </span>
                                    <span class="block text-xs mt-1">{{ $candidate['claim_description'] }}</span>
                                    @if ($candidate['claim_matched_at'])
                                        <span class="block text-xs text-gray-400">
                                            {{ __('reconciliation.match.reconciled_matched_at', [
                                                'date' => $candidate['claim_matched_at']->format('d M Y'),
                                            ]) }}
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <h2 class="text-lg font-semibold text-gray-800 mb-1">{{ __('reconciliation.transfer.title') }}</h2>
        <p class="text-sm text-gray-500 mb-4">
            {{ __('reconciliation.transfer.intro') }}
        </p>
        <form action="{{ route('reconciliation.transfer', $transaction) }}" method="POST" class="flex flex-wrap items-end gap-3">
            @csrf
            <div>
                <label for="bank_account_id" class="block text-sm font-medium text-gray-700 mb-1">
                    {{ $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_CREDIT
                        ? __('reconciliation.transfer.account_in')
                        : __('reconciliation.transfer.account_out') }}
                </label>
                <select name="bank_account_id" id="bank_account_id" required
                    class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                    @foreach ($bankAccounts as $account)
                        <option value="{{ $account->id }}">{{ $account->code }} — {{ $account->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="counterpart_account_id" class="block text-sm font-medium text-gray-700 mb-1">
                    {{ $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_CREDIT
                        ? __('reconciliation.transfer.source')
                        : __('reconciliation.transfer.destination') }}
                </label>
                <select name="counterpart_account_id" id="counterpart_account_id"
                    class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                    <option value="">{{ __('reconciliation.transfer.external_option') }}</option>
                    @foreach ($bankAccounts as $account)
                        <option value="{{ $account->id }}">{{ $account->code }} — {{ $account->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex-1 min-w-[240px]">
                <label for="transfer_notes" class="block text-sm font-medium text-gray-700 mb-1">
                    {{ __('reconciliation.transfer.notes') }}
                </label>
                <input type="text" name="notes" id="transfer_notes" maxlength="500"
                    placeholder="{{ __('reconciliation.transfer.notes_placeholder') }}"
                    class="w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
            </div>
            <button type="submit"
                class="px-4 py-2 bg-indigo-600 text-white text-sm font-medium rounded-md hover:bg-indigo-700">
                {{ __('reconciliation.transfer.submit') }}
            </button>
            @error('bank_account_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
            @error('counterpart_account_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
        </form>
    </div>

    @if ($payableAccounts->isNotEmpty())
        <div class="bg-white rounded-lg shadow p-6 mb-6">
            <h2 class="text-lg font-semibold text-gray-800 mb-1">{{
                $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_DEBIT
                    ? __('reconciliation.settlement.title')
                    : __('reconciliation.settlement.refund_title')
            }}</h2>
            <p class="text-sm text-gray-500 mb-4">
                {{
                    $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_DEBIT
                        ? __('reconciliation.settlement.intro')
                        : __('reconciliation.settlement.refund_intro')
                }}
            </p>
            <form action="{{ route('reconciliation.settle-payroll', $transaction) }}" method="POST" class="flex flex-wrap items-end gap-3">
                @csrf
                <div>
                    <label for="payable_account_id" class="block text-sm font-medium text-gray-700 mb-1">
                        {{ __('reconciliation.settlement.payable_account') }}
                    </label>
                    <select name="payable_account_id" id="payable_account_id" required
                        class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                        @foreach ($payableAccounts as $account)
                            <option value="{{ $account->id }}">{{ $account->code }} — {{ $account->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="settlement_bank_account_id" class="block text-sm font-medium text-gray-700 mb-1">
                        {{
                            $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_DEBIT
                                ? __('reconciliation.settlement.bank_account')
                                : __('reconciliation.settlement.refund_bank_account')
                        }}
                    </label>
                    <select name="bank_account_id" id="settlement_bank_account_id" required
                        class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                        @foreach ($bankAccounts as $account)
                            <option value="{{ $account->id }}">{{ $account->code }} — {{ $account->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex-1 min-w-[240px]">
                    <label for="settlement_notes" class="block text-sm font-medium text-gray-700 mb-1">
                        {{ __('reconciliation.settlement.notes') }}
                    </label>
                    <input type="text" name="notes" id="settlement_notes" maxlength="500"
                        placeholder="{{ __('reconciliation.settlement.notes_placeholder') }}"
                        class="w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <button type="submit"
                    class="px-4 py-2 bg-indigo-600 text-white text-sm font-medium rounded-md hover:bg-indigo-700">
                    {{
                        $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_DEBIT
                            ? __('reconciliation.settlement.submit')
                            : __('reconciliation.settlement.refund_submit')
                    }}
                </button>
                @error('payable_account_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                @error('bank_account_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
            </form>
        </div>
    @endif

    @if ($transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_DEBIT && $employees->isNotEmpty())
        <div class="bg-white rounded-lg shadow p-6 mb-6">
            <h2 class="text-lg font-semibold text-gray-800 mb-1">{{ __('reconciliation.advance.title') }}</h2>
            <p class="text-sm text-gray-500 mb-4">{{ __('reconciliation.advance.intro') }}</p>
            <form action="{{ route('reconciliation.employee-advance', $transaction) }}" method="POST" class="flex flex-wrap items-end gap-3">
                @csrf
                <div>
                    <label for="advance_employee_id" class="block text-sm font-medium text-gray-700 mb-1">
                        {{ __('reconciliation.advance.employee') }}
                    </label>
                    <select name="employee_id" id="advance_employee_id" required
                        class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                        @foreach ($employees as $employee)
                            <option value="{{ $employee->id }}" @selected(old('employee_id') == $employee->id)>{{ $employee->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="advance_bank_account_id" class="block text-sm font-medium text-gray-700 mb-1">
                        {{ __('reconciliation.advance.bank_account') }}
                    </label>
                    <select name="bank_account_id" id="advance_bank_account_id" required
                        class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                        @foreach ($bankAccounts as $account)
                            <option value="{{ $account->id }}" @selected(old('bank_account_id') == $account->id)>{{ $account->code }} — {{ $account->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex-1 min-w-[240px]">
                    <label for="advance_notes" class="block text-sm font-medium text-gray-700 mb-1">
                        {{ __('reconciliation.advance.notes') }}
                    </label>
                    <input type="text" name="notes" id="advance_notes" maxlength="500" value="{{ old('notes') }}"
                        placeholder="{{ __('reconciliation.advance.notes_placeholder') }}"
                        class="w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <button type="submit"
                    class="px-4 py-2 bg-indigo-600 text-white text-sm font-medium rounded-md hover:bg-indigo-700">
                    {{ __('reconciliation.advance.submit') }}
                </button>
                @error('employee_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                @error('bank_account_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
            </form>
        </div>
    @endif

    @if ($bankAccounts->isNotEmpty())
        <div class="bg-white rounded-lg shadow p-6 mb-6">
            <h2 class="text-lg font-semibold text-gray-800 mb-1">{{
                $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_CREDIT
                    ? __('reconciliation.interest_fees.interest_title')
                    : __('reconciliation.interest_fees.fee_title')
            }}</h2>
            <p class="text-sm text-gray-500 mb-4">
                {{
                    $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_CREDIT
                        ? __('reconciliation.interest_fees.interest_intro')
                        : __('reconciliation.interest_fees.fee_intro')
                }}
            </p>
            <form action="{{ route('reconciliation.bank-charge', $transaction) }}" method="POST" class="flex flex-wrap items-end gap-3">
                @csrf
                <div>
                    <label for="bank_charge_bank_account_id" class="block text-sm font-medium text-gray-700 mb-1">
                        {{
                            $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_CREDIT
                                ? __('reconciliation.interest_fees.interest_bank_account')
                                : __('reconciliation.interest_fees.fee_bank_account')
                        }}
                    </label>
                    <select name="bank_account_id" id="bank_charge_bank_account_id" required
                        class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                        @foreach ($bankAccounts as $account)
                            <option value="{{ $account->id }}">{{ $account->code }} — {{ $account->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex-1 min-w-[240px]">
                    <label for="bank_charge_notes" class="block text-sm font-medium text-gray-700 mb-1">
                        {{ __('reconciliation.interest_fees.notes') }}
                    </label>
                    <input type="text" name="notes" id="bank_charge_notes" maxlength="500"
                        placeholder="{{ __('reconciliation.interest_fees.notes_placeholder') }}"
                        class="w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <button type="submit"
                    class="px-4 py-2 bg-indigo-600 text-white text-sm font-medium rounded-md hover:bg-indigo-700">
                    {{
                        $transaction->type === \Modules\Reconciliation\Models\BankTransaction::TYPE_CREDIT
                            ? __('reconciliation.interest_fees.interest_submit')
                            : __('reconciliation.interest_fees.fee_submit')
                    }}
                </button>
                @error('bank_account_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
            </form>
        </div>
    @endif

    <div class="bg-white rounded-lg shadow p-6">
        <h2 class="text-lg font-semibold text-gray-800 mb-1">Match by id</h2>
        <p class="text-sm text-gray-500 mb-4">
            For anything the search can't surface — an older payment, a journal entry — enter its type and id directly.
        </p>
        <form action="{{ route('reconciliation.match.store', $transaction) }}" method="POST" class="flex flex-wrap items-end gap-3">
            @csrf
            <div>
                <label for="manual_type" class="block text-sm font-medium text-gray-700 mb-1">Type</label>
                <select name="type" id="manual_type"
                    class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
                    <option value="payment">Payment</option>
                    <option value="bill_payment">Supplier payment</option>
                    <option value="reimbursement_payment">Employee reimbursement</option>
                    <option value="ledger">Ledger entry</option>
                </select>
            </div>
            <div>
                <label for="target_id" class="block text-sm font-medium text-gray-700 mb-1">Id</label>
                <input type="number" name="target_id" id="target_id" min="1" required
                    class="w-32 rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
            </div>
            <div class="flex-1 min-w-[240px]">
                <label for="notes" class="block text-sm font-medium text-gray-700 mb-1">Notes (optional)</label>
                <input type="text" name="notes" id="notes" maxlength="500"
                    class="w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
            </div>
            <button type="submit"
                class="px-4 py-2 bg-indigo-600 text-white text-sm font-medium rounded-md hover:bg-indigo-700">Match</button>
        </form>
    </div>
@endsection
