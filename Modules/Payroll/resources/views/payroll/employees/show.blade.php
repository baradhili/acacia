@extends('layouts.app')
@section('title', $employee->name.' — staff')
@section('content')

    <div class="mb-6 flex justify-between items-start">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">{{ $employee->name }}</h1>
            <p class="text-sm text-gray-500 mt-1">
                {{ ucfirst($employee->employment_type) }} ·
                <span class="px-2 py-1 text-xs font-medium rounded-full
                    {{ $employee->status === 'active' ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-600' }}">
                    {{ ucfirst($employee->status) }}
                </span>
                @if ($employee->start_date)
                    · since {{ $employee->start_date->format('M Y') }}
                @endif
            </p>
        </div>
        <div class="flex gap-2">
            <a href="{{ route('payroll.employees.index') }}"
                class="px-3 py-2 border border-gray-300 rounded-lg text-gray-700 text-sm hover:bg-gray-50">All staff</a>
            <a href="{{ route('payroll.employees.edit', $employee) }}"
                class="px-3 py-2 bg-indigo-600 text-white rounded-lg text-sm hover:bg-indigo-700">Edit staff member</a>
        </div>
    </div>

    <div class="bg-white rounded-lg shadow p-6 max-w-3xl">
        <h2 class="text-base font-semibold text-gray-800 mb-4">Payroll details</h2>
        <dl class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-4 text-sm">
            <div>
                <dt class="text-xs font-medium text-gray-500 uppercase">Email</dt>
                <dd class="mt-1 text-gray-900">{{ $employee->email ?: '—' }}</dd>
            </div>
            <div>
                <dt class="text-xs font-medium text-gray-500 uppercase">Linked login</dt>
                <dd class="mt-1 text-gray-900">
                    @if ($employee->user)
                        {{ $employee->user->name }} <span class="text-gray-500">({{ $employee->user->email }})</span>
                    @else
                        <span class="text-gray-400">no linked user</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-xs font-medium text-gray-500 uppercase">TFN</dt>
                <dd class="mt-1 text-gray-900">
                    {{-- the 47% no-TFN rate is a withholding rule: it only threatens payees PAYG applies to --}}
                    @if ($employee->withholdsPayg())
                        {{ $employee->tfn ?: 'NO TFN — 47% withholding' }}
                    @else
                        {{ $employee->tfn ?: 'not on file' }}
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-xs font-medium text-gray-500 uppercase">Tax treatment</dt>
                <dd class="mt-1 text-gray-900">
                    @if ($employee->withholdsPayg())
                        Scale {{ $employee->taxScale() }} ·
                        {{ $employee->tax_free_threshold ? 'claiming' : 'not claiming' }} the tax-free threshold
                    @else
                        No PAYG withholding — the contractor handles their own tax
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-xs font-medium text-gray-500 uppercase">Payment basis</dt>
                <dd class="mt-1 text-gray-900">
                    @if ($employee->payment_basis === 'salary')
                        Salary — ${{ number_format((float) $employee->annual_salary, 0) }}/yr
                    @elseif ($employee->hourly_rate !== null)
                        Hourly — ${{ rtrim(rtrim(number_format((float) $employee->hourly_rate, 4), '0'), '.') }}/hr
                    @else
                        —
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-xs font-medium text-gray-500 uppercase">Super</dt>
                <dd class="mt-1 text-gray-900">
                    @if (! $employee->earnsSuper())
                        {{-- the engine's own precedence: earnsSuper() gates everything, even a stored rate --}}
                        No super — this contractor's contract is not wholly for labour
                    @elseif ($employee->super_rate !== null)
                        {{-- stored as a fraction (0.115 = 11.5%): PayrollService multiplies earnings by it --}}
                        {{ rtrim(rtrim(number_format((float) $employee->super_rate * 100, 2), '0'), '.') }}%
                        <span class="text-gray-500">· custom rate</span>
                    @else
                        {{-- null = the SG rate in force at pay time; today's shown --}}
                        {{ rtrim(rtrim(number_format($sgRate * 100, 2), '0'), '.') }}%
                        <span class="text-gray-500">· super guarantee default</span>
                    @endif
                    @if ($employee->super_fund)
                        <span class="text-gray-500">· {{ $employee->super_fund }}</span>
                    @endif
                    @if ($employee->super_member_id)
                        <span class="text-gray-500">· {{ $employee->super_member_id }}</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-xs font-medium text-gray-500 uppercase">Flags</dt>
                <dd class="mt-1 space-x-1">
                    @if ($employee->is_closely_linked)
                        <span class="px-2 py-0.5 text-xs rounded-full bg-purple-100 text-purple-800">closely linked</span>
                    @endif
                    @if ($employee->is_personal_services)
                        <span class="px-2 py-0.5 text-xs rounded-full bg-orange-100 text-orange-800">PSI</span>
                    @endif
                    @if ($employee->labour_only)
                        <span class="px-2 py-0.5 text-xs rounded-full bg-blue-100 text-blue-800">labour only (SG)</span>
                    @endif
                    @unless ($employee->is_closely_linked || $employee->is_personal_services || $employee->labour_only)
                        <span class="text-gray-400">none</span>
                    @endunless
                </dd>
            </div>
            <div>
                <dt class="text-xs font-medium text-gray-500 uppercase">Employment period</dt>
                <dd class="mt-1 text-gray-900">
                    {{ $employee->start_date?->format('d M Y') ?? '—' }} →
                    {{ $employee->end_date?->format('d M Y') ?? 'ongoing' }}
                </dd>
            </div>
            @if ($employee->notes)
                <div class="md:col-span-2">
                    <dt class="text-xs font-medium text-gray-500 uppercase">Notes</dt>
                    <dd class="mt-1 text-gray-900 whitespace-pre-line">{{ $employee->notes }}</dd>
                </div>
            @endif
        </dl>
    </div>

    {{-- The payee's own report (null when no entity resolves): the tax
         and super still owed on their behalf — their slice of the
         entity-wide allocation (PayrollReportService) — with the pay
         runs behind it, then their wage payments for the chosen year --}}
    @if ($report !== null)
        <div class="mb-8 mt-6">
            <div class="flex items-baseline justify-between mb-4">
                <h2 class="text-lg font-semibold text-gray-800">{{ __('payroll.reports.owed_title') }}</h2>
                <span class="text-sm text-gray-500">{{ __('payroll.reports.as_at', ['date' => now()->format('d M Y')]) }}</span>
            </div>

            <div class="grid grid-cols-2 gap-4 mb-4">
                <div class="bg-white rounded-lg shadow p-4">
                    <p class="text-xs font-medium text-gray-500">{{ __('payroll.reports.owed_payg_tile') }}</p>
                    <p class="text-xl font-bold text-gray-800">${{ number_format($report['owed']['payg'], 2) }}</p>
                </div>
                <div class="bg-white rounded-lg shadow p-4">
                    <p class="text-xs font-medium text-gray-500">{{ __('payroll.reports.owed_super_tile') }}</p>
                    <p class="text-xl font-bold text-gray-800">${{ number_format($report['owed']['super'], 2) }}</p>
                </div>
            </div>

            {{-- The account-level facts the per-payee figures sit inside --}}
            @foreach (['payg', 'super'] as $key)
                @php
                    $liability = $report['liabilities'][$key];
                    $needsNote = $liability['missing_account'] || $liability['credit'] > 0 || $liability['unattributed'] > 0;
                @endphp
                @if ($needsNote)
                    <div class="mb-4 bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg text-sm space-y-1">
                        @if ($liability['missing_account'])
                            <p>{{ __('payroll.reports.missing_account', [
                                'account' => __('payroll.reports.account_'.$key),
                                'code' => $liability['code'],
                            ]) }}</p>
                        @elseif ($liability['credit'] > 0)
                            <p>{{ __('payroll.reports.credit_'.$key, ['amount' => '$'.number_format($liability['credit'], 2)]) }}</p>
                        @endif
                        @if ($liability['unattributed'] > 0)
                            <p>{{ __('payroll.reports.unattributed', [
                                'amount' => '$'.number_format($liability['unattributed'], 2),
                                'account' => __('payroll.reports.account_'.$key),
                            ]) }}</p>
                        @endif
                    </div>
                @endif
            @endforeach

            <div class="bg-white rounded-lg shadow overflow-hidden">
                <h3 class="px-4 py-3 text-sm font-semibold text-gray-800">{{ __('payroll.reports.outstanding_title') }}</h3>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.pay_day') }}</th>
                                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.pay_run') }}</th>
                                <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.payg_outstanding') }}</th>
                                <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.super_outstanding') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @forelse ($report['outstanding'] as $row)
                                <tr class="hover:bg-gray-50">
                                    <td class="px-4 py-3 text-gray-900">{{ $row['pay_date']->format('d M Y') }}</td>
                                    <td class="px-4 py-3">
                                        <a href="{{ route('payroll.runs.show', $row['run_id']) }}" class="text-indigo-600 hover:text-indigo-900">
                                            {{ $row['period_start']->format('d M Y') }} – {{ $row['period_end']->format('d M Y') }}
                                        </a>
                                        <span class="text-gray-500"> · {{ __('payroll.reports.frequencies.'.$row['frequency']) }}</span>
                                    </td>
                                    <td class="px-4 py-3 text-right text-gray-900">{{ $row['payg'] > 0 ? '$'.number_format($row['payg'], 2) : '—' }}</td>
                                    <td class="px-4 py-3 text-right text-gray-900">{{ $row['super'] > 0 ? '$'.number_format($row['super'], 2) : '—' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="px-4 py-8 text-center text-gray-500">{{ __('payroll.reports.nothing_outstanding') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                        @if ($report['outstanding'])
                            <tfoot class="bg-gray-50 border-t border-gray-200">
                                <tr class="font-semibold text-gray-900">
                                    <td class="px-4 py-3" colspan="2">{{ __('payroll.reports.total') }}</td>
                                    <td class="px-4 py-3 text-right">${{ number_format($report['owed']['payg'], 2) }}</td>
                                    <td class="px-4 py-3 text-right">${{ number_format($report['owed']['super'], 2) }}</td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
                <p class="px-4 py-4 text-xs text-gray-500">
                    {{ __('payroll.reports.owed_basis') }}
                    {{ __('payroll.reports.entity_position', [
                        'payg' => '$'.number_format($report['liabilities']['payg']['owed'], 2),
                        'super' => '$'.number_format($report['liabilities']['super']['owed'], 2),
                    ]) }}
                </p>
            </div>
        </div>

        {{-- Wage payments for the chosen financial year, by pay day --}}
        <div class="bg-white rounded-lg shadow overflow-hidden">
            <div class="p-6">
                <h2 class="text-lg font-semibold text-gray-800 mb-4">{{ __('payroll.reports.payments_title') }}</h2>
                @include('payroll.reports.fy-picker', ['report' => $report])
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.pay_day') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.pay_run') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.hours') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.gross') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.payg_withheld') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.super') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.net_paid') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($report['payments'] as $payment)
                            <tr class="hover:bg-gray-50">
                                <td class="px-4 py-3 text-gray-900">{{ $payment['pay_date']->format('d M Y') }}</td>
                                <td class="px-4 py-3">
                                    <a href="{{ route('payroll.runs.show', $payment['run_id']) }}" class="text-indigo-600 hover:text-indigo-900">
                                        {{ $payment['period_start']->format('d M Y') }} – {{ $payment['period_end']->format('d M Y') }}
                                    </a>
                                    <span class="text-gray-500"> · {{ __('payroll.reports.frequencies.'.$payment['frequency']) }}</span>
                                </td>
                                <td class="px-4 py-3 text-right text-gray-600">{{ $payment['hours'] === null ? '—' : number_format($payment['hours'], 2) }}</td>
                                <td class="px-4 py-3 text-right text-gray-900">${{ number_format($payment['gross'], 2) }}</td>
                                <td class="px-4 py-3 text-right text-gray-600">${{ number_format($payment['payg'], 2) }}</td>
                                <td class="px-4 py-3 text-right text-gray-600">${{ number_format($payment['super'], 2) }}</td>
                                <td class="px-4 py-3 text-right text-gray-900">${{ number_format($payment['net'], 2) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-8 text-center text-gray-500">{{ __('payroll.reports.no_payments') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if ($report['payments'])
                        <tfoot class="bg-gray-50 border-t border-gray-200">
                            <tr class="font-semibold text-gray-900">
                                <td class="px-4 py-3" colspan="2">{{ __('payroll.reports.total') }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($report['totals']['hours'], 2) }}</td>
                                <td class="px-4 py-3 text-right">${{ number_format($report['totals']['gross'], 2) }}</td>
                                <td class="px-4 py-3 text-right">${{ number_format($report['totals']['payg'], 2) }}</td>
                                <td class="px-4 py-3 text-right">${{ number_format($report['totals']['super'], 2) }}</td>
                                <td class="px-4 py-3 text-right">${{ number_format($report['totals']['net'], 2) }}</td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <p class="px-4 py-4 text-xs text-gray-500">{{ __('payroll.reports.processed_only') }}</p>
        </div>
    @endif

    @if (\Route::has('skills.employees.show'))
        @include('skills::partials.payee-skills', ['employee' => $employee])
    @endif

    @if (\Route::has('resumes.index'))
        @include('resumes::partials.payee-resumes', ['employee' => $employee])
    @endif
@endsection
