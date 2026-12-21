<?php

namespace Modules\Payroll\Services;

use App\Services\FiscalYearService;
use App\Services\OpeningBalances;
use Carbon\Carbon;
use IFRS\Models\Account;
use IFRS\Models\Entity;
use IFRS\Models\ReportingPeriod;
use Illuminate\Support\Collection;
use Modules\Payroll\Models\Employee;
use Modules\Payroll\Models\PayRun;
use Modules\Payroll\Models\Payslip;

/**
 * Read-side payroll reporting: the tax and super the entity still owes
 * on its payees' behalf, and the wages it has paid them.
 *
 * Owed is the ledger's answer, not a payslip tally. A processed run
 * credits PAYG withholding (2210) and super payable (2220) per
 * payslip, but remittances land on those accounts whole — a BAS
 * settlement nets the entire unpaid PAYG balance and a bank-feed
 * payroll liability payment (Reconciliation's PayrollLiabilityService)
 * clears whatever one bank line paid — and nothing records whose
 * money it was. So the entity's owed figure is the account's closing
 * balance (OpeningBalances::balanceAt, the balance-sheet basis), and
 * a payee's share is an allocation: the amount settled on the account
 * is applied to the entity's processed payslips oldest pay day first,
 * and whatever is left on a payee's payslips is theirs. Oldest first
 * mirrors how remittances are made — each BAS or SG quarter clears
 * the accruals of the period it covers — and makes the payees' figures
 * sum to the account balance, so the reports cannot disagree with the
 * balance sheet. A payment earmarked for one payee out of turn (a
 * director's super paid before the staff's) is invisible here and
 * lands on the oldest accruals instead.
 *
 * Stated from the account's side, the rule is that whatever credit
 * remains sits on the newest accruals, capped at payroll's own; credit
 * beyond them (an opening balance, a refund, a manual journal) is
 * carried as `unattributed` and never handed to a payee, and a debit
 * balance (over-remitted, refund due) is `credit`. An opening balance
 * thus clears before any payslip, as the oldest accrual of all. Credit
 * that lands inside the accruals cannot be told from unpaid accruals
 * and reads as owed on the newest pay days. Only processed runs count
 * — a draft's payslips have posted nothing — and only runs whose pay
 * day has arrived: the balance is as at now, and a future-dated run's
 * journals are not in it yet.
 */
class PayrollReportService
{
    /**
     * The liabilities payroll accrues on its payees' behalf, keyed by
     * the name the reports use and mapped to the payroll config key
     * their ledger account resolves by — the same accounts
     * PayrollService credits and PayrollLiabilityService settles.
     */
    public const LIABILITIES = [
        'payg' => 'payg_withholding',
        'super' => 'super_payable',
    ];

    /** The payslip column each liability accrues through. */
    protected const COLUMNS = [
        'payg' => 'payg_withheld',
        'super' => 'super',
    ];

    public function __construct(protected FiscalYearService $fiscalYears) {}

    /**
     * Tax and super still owed, as at now: the entity-wide position per
     * liability, and each payee's allocated share.
     *
     * @return array{
     *   liabilities: array<string, array{code: mixed, accrued: float, settled: float, owed: float, unattributed: float, credit: float, missing_account: bool}>,
     *   employees: array<int, array{payg: float, super: float}>
     * }
     */
    public function owed(Entity $entity): array
    {
        $payslips = $this->processed($entity);
        ['liabilities' => $liabilities, 'remaining' => $remaining] = $this->allocate($entity, $payslips);

        return [
            'liabilities' => $liabilities,
            'employees' => array_map($this->dollarsAll(...), $this->owedByEmployee($payslips, $remaining)),
        ];
    }

    /**
     * One payee's report: what is still owed on their behalf, the pay
     * runs that make it up, and the wages paid to them in a financial
     * year. The owed part is this payee's slice of the entity-wide
     * allocation (see the class docblock), so every payee's processed
     * payslips are loaded however short this one's own history is.
     *
     * @return array{
     *   liabilities: array<string, array{code: mixed, accrued: float, settled: float, owed: float, unattributed: float, credit: float, missing_account: bool}>,
     *   owed: array{payg: float, super: float},
     *   outstanding: list<array{pay_date: Carbon, period_start: Carbon, period_end: Carbon, frequency: string, run_id: int, hours: ?float, payg: float, super: float}>,
     *   fy: int,
     *   years: array<int, array{start: Carbon, end: Carbon}>,
     *   payments: list<array{pay_date: Carbon, period_start: Carbon, period_end: Carbon, frequency: string, run_id: int, hours: ?float, gross: float, payg: float, super: float, net: float}>,
     *   totals: array{hours: float, gross: float, payg: float, super: float, net: float}
     * }
     */
    public function employeeReport(Entity $entity, Employee $employee, ?int $fy): array
    {
        $payslips = $this->processed($entity);
        ['liabilities' => $liabilities, 'remaining' => $remaining] = $this->allocate($entity, $payslips);

        $mine = $payslips->where('employee_id', $employee->id)->values();

        $outstanding = [];
        foreach ($mine as $payslip) {
            $row = $this->paymentRow($payslip);
            $row['payg'] = $this->dollars($remaining[$payslip->id]['payg']);
            $row['super'] = $this->dollars($remaining[$payslip->id]['super']);

            if ($row['payg'] > 0 || $row['super'] > 0) {
                $outstanding[] = $row;
            }
        }

        $years = $this->years($entity, $mine);
        $year = $this->resolveYear($entity, $mine, $years, $fy);
        $paid = $this->paidIn($entity, $mine, $year)->reverse()->values();

        return [
            'liabilities' => $liabilities,
            'owed' => $this->dollarsAll($this->owedByEmployee($mine, $remaining)[$employee->id] ?? ['payg' => 0, 'super' => 0]),
            'outstanding' => $outstanding,
            'fy' => $year,
            'years' => $years,
            'payments' => $paid->map($this->paymentRow(...))->all(),
            'totals' => $this->dollarsAll($this->totals($paid)),
        ];
    }

    /**
     * The entity-wide wage report: every payee's wages for a financial
     * year beside the tax and super still owed on their behalf. Payees
     * paid in the year are listed, plus anyone still owed for — a payee
     * whose last run was years ago belongs on the report until their
     * super is remitted.
     *
     * @return array{
     *   liabilities: array<string, array{code: mixed, accrued: float, settled: float, owed: float, unattributed: float, credit: float, missing_account: bool}>,
     *   fy: int,
     *   years: array<int, array{start: Carbon, end: Carbon}>,
     *   rows: list<array{employee: Employee, owed: array{payg: float, super: float}, paid: array{hours: float, gross: float, payg: float, super: float, net: float}}>,
     *   totals: array{owed: array{payg: float, super: float}, paid: array{hours: float, gross: float, payg: float, super: float, net: float}}
     * }
     */
    public function entityReport(Entity $entity, ?int $fy): array
    {
        $payslips = $this->processed($entity);
        ['liabilities' => $liabilities, 'remaining' => $remaining] = $this->allocate($entity, $payslips);
        $owed = $this->owedByEmployee($payslips, $remaining);

        $years = $this->years($entity, $payslips);
        $year = $this->resolveYear($entity, $payslips, $years, $fy);
        $paid = $this->paidIn($entity, $payslips, $year);

        $figures = [];
        foreach ($paid as $payslip) {
            $figures[$payslip->employee_id] = $this->addTotals($figures[$payslip->employee_id] ?? null, $payslip);
        }

        $employees = Employee::with('user')
            ->whereIn('id', array_unique([...array_keys($figures), ...array_keys($owed)]))
            ->get()
            ->sortBy('name')
            ->values();

        $rows = [];
        foreach ($employees as $employee) {
            $rows[] = [
                'employee' => $employee,
                'owed' => $this->dollarsAll($owed[$employee->id] ?? ['payg' => 0, 'super' => 0]),
                'paid' => $this->dollarsAll($figures[$employee->id] ?? $this->zeroTotals()),
            ];
        }

        // Every payee still owed for is on the report, so the column
        // total is the sum of their shares — the account balances.
        $owedTotal = ['payg' => 0, 'super' => 0];
        foreach ($owed as $share) {
            $owedTotal['payg'] += $share['payg'];
            $owedTotal['super'] += $share['super'];
        }

        return [
            'liabilities' => $liabilities,
            'fy' => $year,
            'years' => $years,
            'rows' => $rows,
            'totals' => [
                'owed' => $this->dollarsAll($owedTotal),
                'paid' => $this->dollarsAll($this->totals($paid)),
            ],
        ];
    }

    /**
     * Everything processed payroll has posted for the entity, oldest
     * pay day first — the order the allocation walks. A run whose pay
     * day has not arrived is excluded: nothing rejects processing a
     * future-dated run, but balanceAt cuts the ledger off at today, so
     * its journals are not in the as-at-now balance yet — it joins the
     * reports the day it is paid. Each payslip carries its run's dates
     * and frequency, so no report needs a second query.
     *
     * @return Collection<int, Payslip>
     */
    protected function processed(Entity $entity): Collection
    {
        return Payslip::query()
            ->join('pay_runs as run', 'run.id', '=', 'payslips.pay_run_id')
            ->where('run.entity_id', $entity->id)
            ->where('run.status', PayRun::STATUS_PROCESSED)
            ->where('run.payment_date', '<=', now()->toDateString())
            ->orderBy('run.payment_date')
            ->orderBy('payslips.id')
            ->get([
                'payslips.id', 'payslips.employee_id', 'payslips.hours', 'payslips.gross',
                'payslips.payg_withheld', 'payslips.super', 'payslips.net_pay',
                'run.id as run_id', 'run.frequency', 'run.period_start', 'run.period_end', 'run.payment_date',
            ]);
    }

    /**
     * Per liability, the entity's position as at now and the settled
     * amount spread over the payslips oldest pay day first.
     *
     * @param  Collection<int, Payslip>  $payslips
     * @return array{
     *   liabilities: array<string, array{code: mixed, accrued: float, settled: float, owed: float, unattributed: float, credit: float, missing_account: bool}>,
     *   remaining: array<int, array<string, int>>
     * }
     */
    protected function allocate(Entity $entity, Collection $payslips): array
    {
        $liabilities = [];
        $remaining = [];

        foreach (self::LIABILITIES as $key => $accountKey) {
            $accrued = 0;
            foreach ($payslips as $payslip) {
                $accrued += $this->cents($payslip->{self::COLUMNS[$key]});
            }

            $account = Account::where('entity_id', $entity->id)
                ->where('code', config("payroll.accounts.{$accountKey}"))
                ->first();
            $missingAccount = $account === null;

            // balanceAt is debit-positive, so a credit balance — owed — comes back negative.
            $balance = $missingAccount ? 0 : -$this->cents(OpeningBalances::balanceAt($account, $entity, Carbon::now()));

            // A debit balance is an over-remittance: a refund is due.
            $credit = max(0, -$balance);
            // Credit beyond payroll's own accruals — an opening balance, a refund, a manual journal — belongs to no payee.
            $unattributed = max(0, $balance - $accrued);
            // With no account to read nothing is known to be settled, so every accrual shows as owed rather than clearing silently.
            $owed = $missingAccount ? $accrued : min(max(0, $balance), $accrued);
            $settled = $accrued - $owed;

            $liabilities[$key] = [
                'code' => config("payroll.accounts.{$accountKey}"),
                'accrued' => $this->dollars($accrued),
                'settled' => $this->dollars($settled),
                'owed' => $this->dollars($owed),
                'unattributed' => $this->dollars($unattributed),
                'credit' => $this->dollars($credit),
                'missing_account' => $missingAccount,
            ];

            $toSettle = $settled;
            foreach ($payslips as $payslip) {
                $amount = $this->cents($payslip->{self::COLUMNS[$key]});
                $take = min($amount, $toSettle);
                $toSettle -= $take;
                $remaining[$payslip->id][$key] = $amount - $take;
            }
        }

        return ['liabilities' => $liabilities, 'remaining' => $remaining];
    }

    /**
     * Each payee's unsettled remainder in cents — the payslips the
     * allocation left uncovered — for the payees with any. Both keys
     * are always set: a payee owing only super still owes no PAYG, and
     * the reports read both without a guard.
     *
     * @param  Collection<int, Payslip>  $payslips
     * @param  array<int, array<string, int>>  $remaining
     * @return array<int, array{payg: int, super: int}>
     */
    protected function owedByEmployee(Collection $payslips, array $remaining): array
    {
        $owed = [];

        foreach ($payslips as $payslip) {
            $left = $remaining[$payslip->id];

            if ($left['payg'] <= 0 && $left['super'] <= 0) {
                continue;
            }

            $owed[$payslip->employee_id] ??= ['payg' => 0, 'super' => 0];
            $owed[$payslip->employee_id]['payg'] += $left['payg'];
            $owed[$payslip->employee_id]['super'] += $left['super'];
        }

        return $owed;
    }

    /**
     * The financial years a report can show for these payslips — every
     * FY from the earliest pay day to the latest, plus the current one
     * — newest first. A year is labelled by its start (the fiscal-year
     * screens' convention: FY 2026 is 1 Jul 2026 – 30 Jun 2027 for a
     * July start); the bounds are the entity's own.
     *
     * @param  Collection<int, Payslip>  $payslips
     * @return array<int, array{start: Carbon, end: Carbon}>
     */
    protected function years(Entity $entity, Collection $payslips): array
    {
        $years = [(int) ReportingPeriod::year(now(), $entity)];
        foreach ($payslips as $payslip) {
            $years[] = (int) ReportingPeriod::year($payslip->payment_date, $entity);
        }

        $years = array_unique($years);
        rsort($years);

        // Years with no payslip between the first and last still count
        // as reportable: an explicit request for one shows that year's
        // empty report instead of silently falling back to another.
        $years = count($years) > 1 ? range(max($years), min($years)) : $years;

        $options = [];
        foreach ($years as $year) {
            ['start' => $start, 'end' => $end] = $this->fiscalYears->bounds($entity, $year);
            $options[$year] = ['start' => $start, 'end' => $end];
        }

        return $options;
    }

    /**
     * The financial year a report shows: the requested one when it is
     * offered, else the current FY — or, for a payee with nothing this
     * year, the latest one they were paid in, so a departed payee's
     * report opens on their last year instead of an empty table.
     *
     * @param  Collection<int, Payslip>  $payslips  oldest pay day first
     * @param  array<int, array{start: Carbon, end: Carbon}>  $years
     */
    protected function resolveYear(Entity $entity, Collection $payslips, array $years, ?int $requested): int
    {
        if ($requested !== null && isset($years[$requested])) {
            return $requested;
        }

        $current = (int) ReportingPeriod::year(now(), $entity);
        $latest = $payslips->isEmpty() ? null : (int) ReportingPeriod::year($payslips->last()->payment_date, $entity);

        return $this->paidIn($entity, $payslips, $current)->isNotEmpty() ? $current : ($latest ?? $current);
    }

    /**
     * The payslips paid in a financial year (by pay day), in the
     * order they came.
     *
     * @param  Collection<int, Payslip>  $payslips
     * @return Collection<int, Payslip>
     */
    protected function paidIn(Entity $entity, Collection $payslips, int $year): Collection
    {
        return $payslips
            ->filter(fn (Payslip $payslip) => (int) ReportingPeriod::year($payslip->payment_date, $entity) === $year)
            ->values();
    }

    /**
     * A payslip as the reports list it. The run columns arrive as raw
     * dates from processed()'s join (not casts on Payslip), hence the
     * parse.
     *
     * @return array{pay_date: Carbon, period_start: Carbon, period_end: Carbon, frequency: string, run_id: int, hours: ?float, gross: float, payg: float, super: float, net: float}
     */
    protected function paymentRow(Payslip $payslip): array
    {
        return [
            'pay_date' => Carbon::parse($payslip->payment_date)->startOfDay(),
            'period_start' => Carbon::parse($payslip->period_start)->startOfDay(),
            'period_end' => Carbon::parse($payslip->period_end)->startOfDay(),
            'frequency' => $payslip->frequency,
            'run_id' => (int) $payslip->run_id,
            'hours' => $payslip->hours === null ? null : (float) $payslip->hours,
            'gross' => (float) $payslip->gross,
            'payg' => (float) $payslip->payg_withheld,
            'super' => (float) $payslip->super,
            'net' => (float) $payslip->net_pay,
        ];
    }

    /**
     * Payslip figures summed, in cents (hours included, as a countable
     * of hundredths).
     *
     * @param  Collection<int, Payslip>  $payslips
     * @return array{hours: int, gross: int, payg: int, super: int, net: int}
     */
    protected function totals(Collection $payslips): array
    {
        return $payslips->reduce(
            fn (?array $carry, Payslip $payslip) => $this->addTotals($carry, $payslip),
            null,
        ) ?? $this->zeroTotals();
    }

    /**
     * @return array{hours: int, gross: int, payg: int, super: int, net: int}
     */
    protected function zeroTotals(): array
    {
        return ['hours' => 0, 'gross' => 0, 'payg' => 0, 'super' => 0, 'net' => 0];
    }

    /**
     * Add one payslip's figures onto a running cents total.
     *
     * @param  array{hours: int, gross: int, payg: int, super: int, net: int}|null  $carry
     * @return array{hours: int, gross: int, payg: int, super: int, net: int}
     */
    protected function addTotals(?array $carry, Payslip $payslip): array
    {
        $carry ??= $this->zeroTotals();

        return [
            'hours' => $carry['hours'] + $this->cents($payslip->hours ?? 0),
            'gross' => $carry['gross'] + $this->cents($payslip->gross),
            'payg' => $carry['payg'] + $this->cents($payslip->payg_withheld),
            'super' => $carry['super'] + $this->cents($payslip->super),
            'net' => $carry['net'] + $this->cents($payslip->net_pay),
        ];
    }

    /**
     * Money is counted in integer cents: payslip amounts and ledger
     * balances are two-decimal values that arrive as strings or
     * floats, and the oldest-first split subtracts them repeatedly.
     */
    protected function cents($amount): int
    {
        return (int) round((float) $amount * 100);
    }

    protected function dollars(int $cents): float
    {
        return round($cents / 100, 2);
    }

    /**
     * @param  array<string, int>  $amounts
     * @return array<string, float>
     */
    protected function dollarsAll(array $amounts): array
    {
        return array_map($this->dollars(...), $amounts);
    }
}
