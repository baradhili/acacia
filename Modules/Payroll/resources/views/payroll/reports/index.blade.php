@extends('layouts.app')
@section('title', __('payroll.reports.title'))
@section('content')

    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-800">{{ __('payroll.reports.title') }}</h1>
        <p class="text-sm text-gray-500 mt-1">{{ __('payroll.reports.intro') }}</p>
    </div>

    {{-- One row per payee: the financial year's wages beside the tax and
         super still owed on their behalf (PayrollReportService) --}}
    <div class="bg-white rounded-lg shadow overflow-hidden">
        <div class="p-6">
            @include('payroll.reports.fy-picker', ['report' => $report])
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.staff') }}</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.owed_payg') }}</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.owed_super') }}</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.hours') }}</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.gross') }}</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.payg_withheld') }}</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.super') }}</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('payroll.reports.net_paid') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200">
                    @forelse ($report['rows'] as $row)
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3">
                                <a href="{{ route('payroll.employees.show', $row['employee']) }}"
                                    class="font-medium text-indigo-600 hover:text-indigo-900">{{ $row['employee']->name }}</a>
                                @if ($row['employee']->email)
                                    <div class="text-xs text-gray-500">{{ $row['employee']->email }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right {{ $row['owed']['payg'] > 0 ? 'font-medium text-amber-700' : 'text-gray-400' }}">
                                {{ $row['owed']['payg'] > 0 ? '$'.number_format($row['owed']['payg'], 2) : '—' }}
                            </td>
                            <td class="px-4 py-3 text-right {{ $row['owed']['super'] > 0 ? 'font-medium text-amber-700' : 'text-gray-400' }}">
                                {{ $row['owed']['super'] > 0 ? '$'.number_format($row['owed']['super'], 2) : '—' }}
                            </td>
                            <td class="px-4 py-3 text-right text-gray-600">{{ number_format($row['paid']['hours'], 2) }}</td>
                            <td class="px-4 py-3 text-right text-gray-900">${{ number_format($row['paid']['gross'], 2) }}</td>
                            <td class="px-4 py-3 text-right text-gray-600">${{ number_format($row['paid']['payg'], 2) }}</td>
                            <td class="px-4 py-3 text-right text-gray-600">${{ number_format($row['paid']['super'], 2) }}</td>
                            <td class="px-4 py-3 text-right text-gray-900">${{ number_format($row['paid']['net'], 2) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-4 py-8 text-center text-gray-500">{{ __('payroll.reports.no_rows') }}</td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($report['rows'])
                    <tfoot class="bg-gray-50 border-t border-gray-200">
                        <tr class="font-semibold text-gray-900">
                            <td class="px-4 py-3">{{ __('payroll.reports.total') }}</td>
                            <td class="px-4 py-3 text-right">${{ number_format($report['totals']['owed']['payg'], 2) }}</td>
                            <td class="px-4 py-3 text-right">${{ number_format($report['totals']['owed']['super'], 2) }}</td>
                            <td class="px-4 py-3 text-right">{{ number_format($report['totals']['paid']['hours'], 2) }}</td>
                            <td class="px-4 py-3 text-right">${{ number_format($report['totals']['paid']['gross'], 2) }}</td>
                            <td class="px-4 py-3 text-right">${{ number_format($report['totals']['paid']['payg'], 2) }}</td>
                            <td class="px-4 py-3 text-right">${{ number_format($report['totals']['paid']['super'], 2) }}</td>
                            <td class="px-4 py-3 text-right">${{ number_format($report['totals']['paid']['net'], 2) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        <p class="px-4 py-4 text-xs text-gray-500">
            {{ __('payroll.reports.owed_basis') }}
            {{ __('payroll.reports.processed_only') }}
        </p>
    </div>
@endsection
