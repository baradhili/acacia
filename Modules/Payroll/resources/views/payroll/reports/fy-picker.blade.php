{{--
    The financial-year picker both payroll reports filter by: a plain
    GET form so the chosen year is a shareable query string. $report
    carries the selectable years (FY => bounds) and the one shown.
--}}
<form method="GET" class="flex flex-wrap items-end gap-3">
    <div>
        <label for="fy" class="block text-sm font-medium text-gray-700 mb-1">{{ __('payroll.reports.financial_year') }}</label>
        <select name="fy" id="fy"
            class="block w-full rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500">
            @foreach ($report['years'] as $year => $bounds)
                <option value="{{ $year }}" {{ $report['fy'] === $year ? 'selected' : '' }}>
                    {{ __('payroll.reports.fy_option', [
                        'year' => $year,
                        'start' => $bounds['start']->format('j M Y'),
                        'end' => $bounds['end']->format('j M Y'),
                    ]) }}
                </option>
            @endforeach
        </select>
    </div>
    <button type="submit" class="px-4 py-2 bg-indigo-600 text-white rounded-md hover:bg-indigo-700 text-sm">
        {{ __('payroll.reports.show') }}
    </button>
</form>
