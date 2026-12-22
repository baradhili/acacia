@extends('layouts.app')
@section('title', 'Invoice ' . $invoice->invoice_number)
@section('content')

    <div class="mb-6 flex justify-between items-center">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">Invoice {{ $invoice->invoice_number }}</h1>
            @php
                // A dot and coloured text — deliberately not a filled pill,
                // which reads as a clickable button next to the real ones.
                $statusDotColors = [
                    'paid' => 'bg-green-600',
                    'overdue' => 'bg-red-600',
                    'partially_paid' => 'bg-yellow-500',
                ];
                $statusTextColors = [
                    'paid' => 'text-green-700',
                    'overdue' => 'text-red-700',
                    'partially_paid' => 'text-yellow-700',
                ];
            @endphp
            <p class="mt-1 flex items-center gap-1.5 text-sm font-medium {{ $statusTextColors[$invoice->status] ?? 'text-gray-500' }}">
                <span class="inline-block size-2 rounded-full {{ $statusDotColors[$invoice->status] ?? 'bg-gray-400' }}"></span>
                {{ ucfirst(str_replace('_', ' ', $invoice->status)) }}
            </p>
        </div>
        <div class="flex gap-2">
            @if($invoice->status === 'draft')
                <form action="{{ route('invoices.send', $invoice) }}" method="POST" class="inline">
                    @csrf
                    <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-lg">
                        Mark as Sent
                    </button>
                </form>
                <a href="{{ route('invoices.edit', $invoice) }}" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg">
                    Edit
                </a>
            @endif
            @if(in_array($invoice->status, ['sent', 'overdue']) && $invoice->amount_paid == 0)
                <form action="{{ route('invoices.unsend', $invoice) }}" method="POST" class="inline"
                    onsubmit="return confirm('Return this invoice to draft? It can then be edited and sent again.');">
                    @csrf
                    <button type="submit" class="bg-gray-200 hover:bg-gray-300 text-gray-700 px-4 py-2 rounded-lg">
                        Return to Draft
                    </button>
                </form>
            @endif
            <a href="{{ route('invoices.downloadPdf', $invoice) }}" class="bg-gray-600 hover:bg-gray-700 text-white px-4 py-2 rounded-lg">
                Download PDF
            </a>
            @if($invoice->status !== 'cancelled' && $invoice->status !== 'draft')
                <a href="{{ route('credit-notes.create-from-invoice', $invoice) }}" class="bg-orange-600 hover:bg-orange-700 text-white px-4 py-2 rounded-lg">
                    Create Credit Note
                </a>
            @endif
            @if($invoice->canBeCancelled())
                <form action="{{ route('invoices.cancel', $invoice) }}" method="POST" class="inline"
                    onsubmit="return confirm('Are you sure you want to cancel this invoice?');">
                    @csrf
                    <button type="submit" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded-lg">
                        Cancel
                    </button>
                </form>
            @endif
        </div>
    </div>

    @if(session('success'))
        <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4">
            {{ session('success') }}
        </div>
    @endif
    @if(session('error'))
        <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
            {{ session('error') }}
        </div>
    @endif
    @if ($errors->any())
        <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
            <ul class="list-disc list-inside text-sm">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Main Invoice Details -->
        <div class="lg:col-span-2 space-y-6">
            <!-- Invoice Details Card -->
            <div class="bg-white rounded-lg shadow p-6">
                <div class="flex justify-between items-start mb-6">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-800">Invoice Details</h2>
                        <p class="text-sm text-gray-600">Issue Date: {{ $invoice->issue_date->format('d M Y') }}</p>
                        <p class="text-sm text-gray-600">Due Date: {{ $invoice->due_date?->format('d M Y') }}
                            @if($invoice->is_overdue)
                                <span class="text-red-600 font-medium">({{ abs($invoice->days_until_due) }} days overdue)</span>
                            @endif
                        </p>
                    </div>
                    <div class="text-right">
                        <p class="text-sm text-gray-600">Created by</p>
                        <p class="font-medium">{{ $invoice->creator?->name ?? 'System' }}</p>
                    </div>
                </div>

                <table class="min-w-full">
                    <thead>
                        <tr class="border-b">
                            <th class="text-left py-2 text-xs font-medium text-gray-500 uppercase">Description</th>
                            <th class="text-right py-2 text-xs font-medium text-gray-500 uppercase">Qty</th>
                            <th class="text-right py-2 text-xs font-medium text-gray-500 uppercase">Unit Price</th>
                            <th class="text-right py-2 text-xs font-medium text-gray-500 uppercase">Tax</th>
                            <th class="text-right py-2 text-xs font-medium text-gray-500 uppercase">Total</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @foreach($invoice->items as $item)
                            <tr>
                                <td class="py-3">{{ $item->description }}</td>
                                <td class="py-3 text-right">{{ number_format($item->quantity, 2) }}</td>
                                <td class="py-3 text-right">${{ $item->formatted_unit_price }}</td>
                                <td class="py-3 text-right">{{ $item->tax_rate }}%</td>
                                <td class="py-3 text-right font-medium">${{ number_format($item->total, 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <div class="mt-4 border-t pt-4">
                    <div class="flex justify-between text-sm mb-1">
                        <span class="text-gray-600">Subtotal</span>
                        <span>${{ number_format($invoice->subtotal, 2) }}</span>
                    </div>
                    <div class="flex justify-between text-sm mb-1">
                        <span class="text-gray-600">Tax (GST 10%)</span>
                        <span>${{ number_format($invoice->tax_amount, 2) }}</span>
                    </div>
                    @if($invoice->discount_amount > 0)
                        <div class="flex justify-between text-sm mb-1">
                            <span class="text-gray-600">Discount</span>
                            <span>-${{ number_format($invoice->discount_amount, 2) }}</span>
                        </div>
                    @endif
                    <div class="flex justify-between text-lg font-bold border-t pt-2">
                        <span>Total</span>
                        <span>${{ number_format($invoice->total, 2) }}</span>
                    </div>
                    @if($invoice->purchaseOrder)
                        <div class="flex justify-between text-sm mt-2 text-gray-500">
                            <span>PO {{ $invoice->purchaseOrder->po_number }} — remaining after this invoice</span>
                            <span>${{ number_format($invoice->po_remaining_after, 2) }}</span>
                        </div>
                    @endif
                </div>
            </div>

            @if($invoice->items->whereNotNull('time_entry_id')->isNotEmpty())
                <!-- Source Time Entries -->
                @php($sourceItems = $invoice->items->whereNotNull('time_entry_id')->values())
                <div class="bg-white rounded-lg shadow p-6" x-data="{ sourceOpen: false }">
                    <div class="flex justify-between items-center mb-4">
                        <h2 class="text-lg font-semibold text-gray-800">{{ __('invoices.source_entries.title') }}</h2>
                        <button type="button" class="text-sm font-medium text-indigo-600 hover:text-indigo-800"
                            @click="sourceOpen = !sourceOpen" :aria-expanded="sourceOpen ? 'true' : 'false'"
                            x-text="sourceOpen ? '{{ __('invoices.source_entries.hide') }}' : '{{ __('invoices.source_entries.show') }}'">
                            {{ __('invoices.source_entries.show') }}
                        </button>
                    </div>
                    <div x-show="sourceOpen" x-cloak>
                        <table class="min-w-full">
                            <thead>
                                <tr class="border-b">
                                    <th class="text-left py-2 text-xs font-medium text-gray-500 uppercase">{{ __('invoices.source_entries.date') }}</th>
                                    <th class="text-left py-2 text-xs font-medium text-gray-500 uppercase">{{ __('invoices.source_entries.staff') }}</th>
                                    <th class="text-left py-2 text-xs font-medium text-gray-500 uppercase">{{ __('invoices.source_entries.client_project') }}</th>
                                    <th class="text-left py-2 text-xs font-medium text-gray-500 uppercase">{{ __('invoices.source_entries.description') }}</th>
                                    <th class="text-right py-2 text-xs font-medium text-gray-500 uppercase">{{ __('invoices.source_entries.hours') }}</th>
                                    <th class="text-right py-2 text-xs font-medium text-gray-500 uppercase">{{ __('invoices.source_entries.rate') }}</th>
                                    <th class="text-right py-2 text-xs font-medium text-gray-500 uppercase">{{ __('invoices.source_entries.amount') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                @foreach($sourceItems as $item)
                                    <tr>
                                        <td class="py-2 whitespace-nowrap">
                                            <a href="{{ route('time-entries.show', $item->timeEntry) }}"
                                                class="text-indigo-600 hover:text-indigo-800">
                                                {{ $item->timeEntry->entry_date?->format('d M Y') ?? '-' }}
                                            </a>
                                        </td>
                                        <td class="py-2">{{ $item->timeEntry->user?->name ?? '-' }}</td>
                                        <td class="py-2">
                                            {{ $item->timeEntry->client?->name ?? ($item->timeEntry->project?->client?->name ?? '-') }}
                                            @if($item->timeEntry->project)
                                                <span class="text-gray-400">/</span> {{ $item->timeEntry->project->name }}
                                            @endif
                                        </td>
                                        <td class="py-3">{{ Str::limit($item->timeEntry->description, 50) }}</td>
                                        <td class="py-2 text-right">{{ number_format($item->timeEntry->hours, 2) }}</td>
                                        <td class="py-2 text-right">${{ number_format($item->timeEntry->effective_rate, 2) }}</td>
                                        <td class="py-2 text-right font-medium">${{ number_format($item->timeEntry->hours * $item->timeEntry->effective_rate, 2) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        @php($sourceHours = $sourceItems->sum(fn ($item) => (float) $item->timeEntry->hours))
                        @php($sourceAmount = $sourceItems->sum(fn ($item) => (float) $item->timeEntry->hours * (float) $item->timeEntry->effective_rate))
                        <p class="mt-3 text-sm text-gray-600">
                            {{ __('invoices.source_entries.totals', [
                                'hours' => number_format($sourceHours, 2),
                                'amount' => number_format($sourceAmount, 2),
                            ]) }}
                        </p>
                    </div>
                </div>
            @endif

            <!-- Payments -->
            <div class="bg-white rounded-lg shadow p-6">
                <h2 class="text-lg font-semibold text-gray-800 mb-4">Payments</h2>

                @if($invoice->allocations->isNotEmpty())
                    <table class="min-w-full mb-4">
                        <thead>
                            <tr class="border-b">
                                <th class="text-left py-2 text-xs font-medium text-gray-500 uppercase">Payment #</th>
                                <th class="text-left py-2 text-xs font-medium text-gray-500 uppercase">Date</th>
                                <th class="text-right py-2 text-xs font-medium text-gray-500 uppercase">Amount</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            @foreach($invoice->allocations as $allocation)
                                <tr>
                                    <td class="py-2">{{ $allocation->payment->payment_number }}</td>
                                    <td class="py-2">{{ $allocation->payment->payment_date->format('d M Y') }}</td>
                                    <td class="py-2 text-right">${{ number_format($allocation->amount, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <p class="text-gray-500 mb-4">No payments received yet.</p>
                @endif

                <div class="flex justify-between items-center p-4 bg-gray-50 rounded-lg">
                    <div>
                        <p class="text-sm text-gray-600">Amount Paid</p>
                        <p class="text-xl font-bold text-green-600">${{ number_format($invoice->amount_paid, 2) }}</p>
                    </div>
                    <div class="text-right">
                        <p class="text-sm text-gray-600">Balance Due</p>
                        <p class="text-xl font-bold {{ $invoice->amount_due > 0 ? 'text-red-600' : 'text-green-600' }}">
                            ${{ number_format($invoice->amount_due, 2) }}
                        </p>
                    </div>
                </div>

                @if(in_array($invoice->status, ['sent', 'partially_paid', 'overdue']) && $invoice->amount_due > 0)
                    <div class="mt-4 flex gap-2">
                        <button type="button" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg"
                            onclick="document.getElementById('paymentModal').classList.remove('hidden')">
                            Record Payment
                        </button>
                    </div>
                @elseif($invoice->status === 'draft' && $invoice->amount_due > 0)
                    <div class="mt-4 flex items-center gap-3">
                        <form action="{{ route('invoices.send', $invoice) }}" method="POST">
                            @csrf
                            <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-lg">
                                Mark as Sent
                            </button>
                        </form>
                        <p class="text-sm text-gray-500">Draft invoices must be sent before payments can be recorded.</p>
                    </div>
                @endif
            </div>

            <!-- Credit Notes -->
            @if($invoice->creditNotes->isNotEmpty())
                <div class="bg-white rounded-lg shadow p-6">
                    <h2 class="text-lg font-semibold text-gray-800 mb-4">Credit Notes</h2>
                    <table class="min-w-full">
                        <thead>
                            <tr class="border-b">
                                <th class="text-left py-2 text-xs font-medium text-gray-500 uppercase">Credit Note #</th>
                                <th class="text-left py-2 text-xs font-medium text-gray-500 uppercase">Date</th>
                                <th class="text-right py-2 text-xs font-medium text-gray-500 uppercase">Amount</th>
                                <th class="text-left py-2 text-xs font-medium text-gray-500 uppercase">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            @foreach($invoice->creditNotes as $cn)
                                <tr>
                                    <td class="py-2">
                                        <a href="{{ route('credit-notes.show', $cn) }}" class="text-indigo-600 hover:text-indigo-800">
                                            {{ $cn->credit_note_number }}
                                        </a>
                                    </td>
                                    <td class="py-2">{{ $cn->issue_date->format('d M Y') }}</td>
                                    <td class="py-2 text-right text-orange-600">-${{ number_format($cn->total, 2) }}</td>
                                    <td class="py-2">
                                        <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full
                                            @if($cn->status === 'applied') bg-green-100 text-green-800
                                            @elseif($cn->status === 'void') bg-gray-100 text-gray-500
                                            @else bg-blue-100 text-blue-800 @endif">
                                            {{ ucfirst($cn->status) }}
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <!-- Notes -->
            @if($invoice->notes)
                <div class="bg-white rounded-lg shadow p-6">
                    <h2 class="text-lg font-semibold text-gray-800 mb-2">Notes</h2>
                    <p class="text-gray-600">{{ $invoice->notes }}</p>
                </div>
            @endif

            <!-- Payment details -->
            @if($companyProfile->bank_account_name || $companyProfile->bank_bsb || $companyProfile->bank_account_number)
                <div class="bg-white rounded-lg shadow p-6">
                    <h2 class="text-lg font-semibold text-gray-800 mb-2">Payment Details</h2>
                    <p class="text-gray-600">
                        @if($companyProfile->bank_account_name)
                            Account Name: {{ $companyProfile->bank_account_name }}<br>
                        @endif
                        @if($companyProfile->bank_bsb)
                            BSB: {{ $companyProfile->formatted_bsb }}
                        @endif
                        @if($companyProfile->bank_bsb && $companyProfile->bank_account_number)
                            &nbsp;·&nbsp;
                        @endif
                        @if($companyProfile->bank_account_number)
                            Account Number: {{ $companyProfile->bank_account_number }}
                        @endif
                    </p>
                </div>
            @endif

            <!-- Documents -->
            <div class="bg-white rounded-lg shadow p-6">
                <div class="flex justify-between items-center mb-4">
                    <h2 class="text-lg font-semibold text-gray-800">Documents</h2>
                    <a href="{{ route('invoices.edit', $invoice) }}" class="text-sm text-indigo-600 hover:text-indigo-800">
                        Upload in Edit View →
                    </a>
                </div>
                
                <!-- Document List -->
                @if($invoice->documents->count() > 0)
                    <div class="border rounded-lg divide-y">
                        @foreach($invoice->documents as $doc)
                            <div class="flex items-center justify-between p-3">
                                <div class="flex items-center">
                                    <svg class="h-5 w-5 text-gray-400 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/>
                                    </svg>
                                    <span class="text-sm font-medium text-gray-900">{{ $doc->name }}</span>
                                </div>
                                <a href="{{ route('documents.download', $doc) }}" class="text-indigo-600 hover:text-indigo-900 text-sm">Download</a>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="text-sm text-gray-500 text-center py-2">No documents attached</p>
                @endif
            </div>
        </div>

        <!-- Sidebar -->
        <div class="space-y-6">
            <!-- Client Info -->
            <div class="bg-white rounded-lg shadow p-6">
                <h2 class="text-lg font-semibold text-gray-800 mb-4">Client</h2>
                <p class="font-medium">{{ $invoice->client->name }}</p>
                <p class="text-gray-600">{{ $invoice->client->email }}</p>
                @if($invoice->client->phone)
                    <p class="text-gray-600">{{ $invoice->client->phone }}</p>
                @endif
                <a href="{{ route('clients.show', $invoice->client) }}" class="text-indigo-600 hover:text-indigo-800 text-sm mt-2 inline-block">
                    View Client →
                </a>
            </div>

            <!-- Project Info -->
            @if($invoice->project)
                <div class="bg-white rounded-lg shadow p-6">
                    <h2 class="text-lg font-semibold text-gray-800 mb-4">Project</h2>
                    <p class="font-medium">{{ $invoice->project->name }}</p>
                    <a href="{{ route('projects.show', $invoice->project) }}" class="text-indigo-600 hover:text-indigo-800 text-sm mt-2 inline-block">
                        View Project →
                    </a>
                </div>
            @endif

            <!-- Quick Actions -->
            <div class="bg-white rounded-lg shadow p-6">
                <h2 class="text-lg font-semibold text-gray-800 mb-4">Quick Actions</h2>
                <div class="space-y-2">
                    <a href="{{ route('invoices.index') }}" class="block text-indigo-600 hover:text-indigo-800">
                        ← Back to Invoices
                    </a>
                    @if($invoice->status === 'draft')
                        <form action="{{ route('invoices.send', $invoice) }}" method="POST">
                            @csrf
                            <button type="submit" class="text-blue-600 hover:text-blue-800">
                                Send Invoice
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <!-- Payment Modal -->
    <div id="paymentModal" class="hidden fixed inset-0 bg-black/50 flex items-center justify-center z-50">
        <div class="bg-white rounded-lg p-6 w-full max-w-md">
            <h3 class="text-lg font-semibold mb-4">Record Payment for Invoice #{{ $invoice->invoice_number }}</h3>
            <p class="text-gray-600 mb-4">Amount Due: <strong>${{ number_format($invoice->amount_due, 2) }}</strong></p>
            
            <form action="{{ route('invoices.recordPayment', $invoice) }}" method="POST">
                @csrf
                <div class="space-y-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Amount *</label>
                        <input type="number" name="amount" value="{{ $invoice->amount_due }}" 
                            step="0.01" min="0.01" max="{{ $invoice->amount_due }}" required
                            class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 w-full">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Payment Date *</label>
                        <input type="date" name="payment_date" value="{{ now()->toDateString() }}" required
                            class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 w-full">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Payment Method *</label>
                        <select name="payment_method" required
                            class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 w-full">
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="credit_card">Credit Card</option>
                            <option value="cash">Cash</option>
                            <option value="cheque">Cheque</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Reference</label>
                        <input type="text" name="reference"
                            class="rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 w-full"
                            placeholder="Transaction ID, Cheque #, etc.">
                    </div>
                </div>
                <div class="flex justify-end gap-2 mt-6">
                    <button type="button" onclick="document.getElementById('paymentModal').classList.add('hidden')"
                        class="bg-gray-100 hover:bg-gray-200 text-gray-700 px-4 py-2 rounded-lg">
                        Cancel
                    </button>
                    <button type="submit" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg">
                        Record Payment
                    </button>
                </div>
            </form>
        </div>
    </div>

@push('styles')
<style>
/* Alpine hides the source-entries panel before init (x-cloak) — no global rule exists. */
[x-cloak] {
    display: none !important;
}
</style>
@endpush

@push('scripts')
<script>
// No document delete handling on show view - delete only available in edit view

// Reopen the payment modal after a failed submission (the page reloads
// with the modal hidden, which used to make validation errors invisible).
@if ($errors->any())
    document.getElementById('paymentModal')?.classList.remove('hidden');
@endif
</script>
@endpush

@endsection
