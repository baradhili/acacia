@php
    // Badge palettes merged from the bills and supplier-payments
    // indexes — the union's status column carries both enums.
    $statusColors = [
        // Bills
        'draft' => 'bg-gray-100 text-gray-800',
        'open' => 'bg-blue-100 text-blue-800',
        'partially_paid' => 'bg-yellow-100 text-yellow-800',
        'paid' => 'bg-green-100 text-green-800',
        'overdue' => 'bg-red-100 text-red-800',
        'cancelled' => 'bg-gray-100 text-gray-500',
        // Payments
        'pending' => 'bg-yellow-100 text-yellow-800',
        'completed' => 'bg-green-100 text-green-800',
        'void' => 'bg-gray-100 text-gray-500',
    ];
@endphp
@if($transactions->isEmpty())
    <p class="text-gray-500 text-center py-4">{{ __('suppliers.transactions.none') }}</p>
@else
    <table class="min-w-full divide-y divide-gray-200">
        <thead class="bg-gray-50">
            <tr>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('suppliers.transactions.date') }}</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('suppliers.transactions.type') }}</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('suppliers.transactions.number') }}</th>
                <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('suppliers.transactions.amount') }}</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('suppliers.transactions.status') }}</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200">
            @foreach($transactions as $transaction)
                <tr>
                    <td class="px-4 py-3 text-sm text-gray-900 whitespace-nowrap">
                        {{ \Illuminate\Support\Carbon::parse($transaction->date)->format('d M Y') }}
                    </td>
                    <td class="px-4 py-3 text-sm text-gray-500 whitespace-nowrap">
                        {{ $transaction->kind === 'bill' ? __('suppliers.transactions.bill') : __('suppliers.transactions.payment') }}
                    </td>
                    <td class="px-4 py-3 text-sm whitespace-nowrap">
                        <a href="{{ $transaction->kind === 'bill'
                            ? route('bills.show', ['bill' => $transaction->id])
                            : route('bill-payments.show', ['bill_payment' => $transaction->id]) }}" class="text-indigo-600 hover:text-indigo-900 font-medium">
                            {{ $transaction->number }}
                        </a>
                    </td>
                    <td class="px-4 py-3 text-sm text-gray-900 text-right whitespace-nowrap">
                        ${{ number_format($transaction->amount, 2) }}
                    </td>
                    <td class="px-4 py-3 whitespace-nowrap">
                        <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full {{ $statusColors[$transaction->status] ?? 'bg-gray-100 text-gray-800' }}">
                            {{ __('suppliers.transactions.statuses.'.$transaction->status) }}
                        </span>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
