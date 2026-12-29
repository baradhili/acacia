<?php

namespace Modules\Payroll\Services;

use App\Models\EntitySetting;
use App\Services\FiscalYearService;
use App\Services\IfrsPosting;
use App\Services\PeriodLockService;
use Carbon\Carbon;
use IFRS\Models\Account;
use IFRS\Models\Entity;
use IFRS\Models\LineItem;
use IFRS\Models\ReportingPeriod;
use IFRS\Scopes\EntityScope;
use IFRS\Transactions\JournalEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Payroll\Models\AdvanceApplication;
use Modules\Payroll\Models\Employee;
use Modules\Payroll\Models\EmployeeAdvance;
use Modules\Payroll\Models\PayRun;
use Modules\Payroll\Models\Payslip;

/**
 * Australian payroll: PAYG withholding from the ATO's NAT 1004
 * Schedule 1 statement of formulas (weekly coefficients in
 * config/payroll.php, converted per pay frequency the way the ATO
 * specifies), super guarantee on ordinary earnings, and the
 * two-stage-style posting the dividend flow uses:
 *
 *   1. Dr Salaries & Wages (gross)      / Cr PAYG Withheld, Cr Wages Payable (net), Cr Employee Advances (deductions)
 *   2. Dr Superannuation Expense        / Cr Superannuation Payable
 *   3. Dr Wages Payable (net)           / Cr Bank
 *
 * PAYG withheld lands in the same 2210 liability the BAS settlement
 * screen nets, so settled PAYG flows through the existing BAS
 * workflow. Closely linked payees and personal services workers are
 * flagged on the employee, snapshotted onto their payslips, and shown
 * on the run — contractors (typically PSI workers) withhold nothing
 * and draw no super.
 *
 * A payslip deduction is a post-tax recovery out of net pay — an
 * employee advance (a personal spend the business card absorbed)
 * paid back. Gross, PAYG and super stay untouched; processing credits
 * each advance's own receivable account (stored when the advance was
 * recorded, so a later account-code override cannot strand it) with
 * the planned recoveries and applies them to the employee's
 * outstanding advances oldest-first (each application recorded), and
 * reversing releases exactly those applications.
 *
 * A psi_residual payee (the conduit-company director) draws the PSI
 * attribution remainder as their gross on quarterly runs — see
 * psiResidualGross() for the gates; an explicit gross always wins at
 * entry, though processing still refuses a psi_residual payslip
 * above the remaining requirement.
 */
class PayrollService
{
    public function __construct(
        protected PeriodLockService $locks,
        protected PsiService $psi,
    ) {}

    /**
     * PAYG withholding for a gross amount in the pay frequency, per
     * NAT 1004 Schedule 1: x is the weekly equivalent of the period's
     * earnings with cents dropped and 99 cents added back (the ATO's
     * construction — the coefficients are calibrated against it, and
     * the "add 99 cents" is what keeps fractional weekly equivalents
     * from under-withholding at rounding boundaries), y = ax - b
     * rounded to the nearest dollar, then scaled back to the period —
     * fortnightly/quarterly exactly (whole weekly dollars), monthly
     * × 13 ÷ 3 rounded to the nearest dollar. The x construction was
     * missing until an STP-certified app cross-check on a quarterly
     * director payment caught it ($7,852 vs our $7,839 — one weekly
     * unit). A payment covering a quarter spreads across its 13
     * weeks: weekly equivalent ÷ 13, result × 13.
     */
    public function withholding(Employee $employee, float $gross, string $frequency): float
    {
        if ($gross <= 0 || ! $employee->withholdsPayg()) {
            return 0.0;
        }

        // No TFN provided → the ATO flat rate. Scale 4 ignores cents
        // on both sides: whole-dollar earnings, whole-dollar result.
        if (empty($employee->tfn)) {
            return (float) floor(floor($gross) * (float) config('payroll.no_tfn_rate', 0.47));
        }

        $scale = $employee->taxScale();

        $y = $this->applyScale($scale, $this->weeklyEarnings($gross, $frequency));
        if ($y <= 0) {
            return 0.0;
        }

        $perPeriod = match ($frequency) {
            'weekly' => $y,
            'fortnightly' => $y * 2,
            'monthly' => round($y * 13 / 3),
            'quarterly' => $y * 13,
        };

        return (float) $perPeriod;
    }

    /**
     * x for the formulas: the weekly equivalent of the period's
     * earnings, cents ignored, plus 99 cents — NAT 1004's stated
     * steps for weekly ("ignore cents, add 99 cents"), fortnightly
     * (÷ 2), monthly (× 3 ÷ 13, with the quirk that an amount ending
     * in exactly 33 cents gains a cent first) and quarterly (÷ 13).
     */
    protected function weeklyEarnings(float $gross, string $frequency): float
    {
        $weekly = match ($frequency) {
            'weekly' => $gross,
            'fortnightly' => $gross / 2,
            'monthly' => (((int) round($gross * 100)) % 100 === 33 ? $gross + 0.01 : $gross) * 3 / 13,
            'quarterly' => $gross / 13,
            default => throw new \InvalidArgumentException("Unknown pay frequency {$frequency}."),
        };

        return floor($weekly) + 0.99;
    }

    /**
     * y = ax - b (x = whole dollars of the weekly equivalent + 99c,
     * against the ATO coefficient bands), rounded to the nearest
     * dollar.
     */
    protected function applyScale(int $scale, float $x): float
    {
        $bands = config("payroll.scale_{$scale}");

        if (! is_array($bands)) {
            throw new \InvalidArgumentException("Unknown PAYG withholding scale {$scale}.");
        }

        foreach ($bands as [$lessThan, $a, $b]) {
            if ($lessThan === null || $x < $lessThan) {
                return round($x * $a - $b);
            }
        }

        return 0.0;
    }

    /**
     * Super contribution on ordinary earnings for a pay date: the
     * employee's own rate, else the super guarantee rate in force
     * (12% from 1 July 2026, 11.5% before).
     */
    public function superContribution(Employee $employee, float $gross, $payDate): float
    {
        if ($gross <= 0 || ! $employee->earnsSuper()) {
            return 0.0;
        }

        $rate = $employee->super_rate ?? $this->sgRate(Carbon::parse($payDate));

        return round($gross * (float) $rate, 2);
    }

    public function sgRate(Carbon $payDate): float
    {
        $rate = 0.095; // pre-2023 fallback

        foreach (config('payroll.sg_rates', []) as $fyStart => $fyRate) {
            if ($payDate->gte(Carbon::parse($fyStart))) {
                $rate = max($rate, (float) $fyRate);
            }
        }

        return $rate;
    }

    /**
     * The gross an employee would draw for a period: salary
     * apportioned per frequency (hourly staff need hours supplied).
     */
    public function defaultGross(Employee $employee, string $frequency): ?float
    {
        if ($employee->payment_basis === Employee::BASIS_SALARY && $employee->annual_salary !== null) {
            $periods = (int) config("payroll.periods_per_year.{$frequency}", 26);

            return round((float) $employee->annual_salary / $periods, 2);
        }

        return null;
    }

    /**
     * The gross a psi_residual payee draws on a run: the entity's PSI
     * attribution remainder for the run's financial year — PSI income
     * less wages already paid to PSI workers this FY (processed runs
     * only, so the draft being built never nets itself out), less
     * PSI-residual payslips already seeded on other DRAFT runs for
     * the same entity and FY — the reservation that keeps two
     * concurrent quarterly drafts from each seeding the full
     * remainder and overpaying when both process. Ordinary draft
     * wages reserve nothing: they are not PSI payments and a draft
     * may never be processed. Refused, with the reason, unless: the
     * run is quarterly (the cadence the conduit-company flow
     * assumes), PSI mode is on (a passed Results Test means the
     * rules — and any required amount — don't apply), exactly one
     * such payee is active (the remainder is entity-wide; two takers
     * would each draw it in full), and the remainder is above zero.
     * An explicit gross override skips all of this.
     */
    protected function psiResidualGross(Employee $employee, PayRun $run): float
    {
        if ($run->frequency !== 'quarterly') {
            throw new \InvalidArgumentException(
                'PSI-residual payslips belong on quarterly runs — pay this payee with an explicit gross instead.'
            );
        }

        $entity = IfrsPosting::resolveEntity();

        if (! EntitySetting::forEntity($entity)->psi_mode) {
            throw new \InvalidArgumentException(
                'PSI mode is off (the Results Test passes, or has not been recorded) — no attribution remainder is defined; pay an explicit gross.'
            );
        }

        $residualPayees = Employee::where('entity_id', $run->entity_id)
            ->where('status', Employee::STATUS_ACTIVE)
            ->where('payment_basis', Employee::BASIS_PSI_RESIDUAL)
            ->count();

        if ($residualPayees > 1) {
            throw new \InvalidArgumentException(
                'More than one PSI-residual payee is active — the remainder is entity-wide; enter an explicit gross.'
            );
        }

        $residual = $this->psiRemainderExcludingRun($run, $entity);

        if ($residual <= 0) {
            throw new \InvalidArgumentException(
                'The PSI attribution remainder for this financial year is zero (or already reserved by another draft run) — nothing is required to pay.'
            );
        }

        return $residual;
    }

    /**
     * The numeric remainder behind psiResidualGross(): attribution
     * net PSI for the run's FY, less PSI-residual payslips seeded on
     * other draft runs for the same entity and FY. Callers that act
     * on the result (createRun's seeding, process()'s staleness
     * check) hold the entity-row lock so concurrent runs serialise
     * instead of both reading the same reservation state.
     */
    protected function psiRemainderExcludingRun(PayRun $run, Entity $entity): float
    {
        $fy = ReportingPeriod::year($run->payment_date, $entity);
        $attribution = $this->psi->attribution($entity, $fy);
        ['start' => $start, 'end' => $end] = (new FiscalYearService)->bounds($entity, $fy);

        $reserved = (float) Payslip::query()
            ->whereHas('payRun', fn ($q) => $q->where('entity_id', $run->entity_id)
                ->where('status', PayRun::STATUS_DRAFT)
                ->where('id', '!=', $run->id)
                ->whereBetween('payment_date', [$start->toDateString(), $end->toDateString()]))
            ->whereHas('employee', fn ($q) => $q->where('payment_basis', Employee::BASIS_PSI_RESIDUAL))
            ->sum('gross');

        return round($attribution['net_psi'] - $reserved, 2);
    }

    /**
     * Processing guard: a psi_residual payslip was computed when it
     * was seeded and the requirement may have moved since. Under the
     * entity lock (the one createRun's seeding holds), re-derive
     * today's remainder and refuse the run when its PSI-residual
     * payslips' COMBINED gross exceeds it — checked per run, not per
     * payslip, so two partial payslips can't each slip under the cap.
     * Reverse the run to draft and re-add the payslips to refresh.
     * Applies to explicit overrides as well: this basis pays what PSI
     * requires and no more, and posting is where that invariant is
     * enforced.
     */
    protected function assertPsiResidualsWithinRemainder(PayRun $run, Entity $entity): void
    {
        $psiPayslips = $run->payslips()
            ->whereHas('employee', fn ($q) => $q->where('payment_basis', Employee::BASIS_PSI_RESIDUAL))
            ->get();

        if ($psiPayslips->isEmpty()) {
            return;
        }

        DB::table('ifrs_entities')->where('id', $run->entity_id)->lockForUpdate()->first();

        $available = $this->psiRemainderExcludingRun($run, $entity);
        $psiGross = round((float) $psiPayslips->sum('gross'), 2);

        if ($psiGross > $available + 0.005) {
            throw new \InvalidArgumentException(sprintf(
                'The run\'s PSI-residual payslips ($%s combined) exceed the remaining PSI requirement ($%s) — reverse the run to draft and re-add the payslip to refresh the amount.',
                number_format($psiGross, 2),
                number_format($available, 2),
            ));
        }
    }

    /**
     * Compute (not persist) a payslip's figures for an employee:
     * gross from the PSI attribution remainder (psi_residual payees),
     * hours × rate, salary apportionment, or an explicit override —
     * in that order of precedence.
     *
     * @return array{hours: ?float, gross: float, payg_withheld: float, super: float, net_pay: float}
     */
    public function computePayslip(Employee $employee, PayRun $run, ?float $hours = null, ?float $grossOverride = null): array
    {
        $gross = $grossOverride ?? match (true) {
            $employee->payment_basis === Employee::BASIS_PSI_RESIDUAL => $this->psiResidualGross($employee, $run),
            $hours !== null && $employee->hourly_rate !== null => round($hours * (float) $employee->hourly_rate, 2),
            default => $this->defaultGross($employee, $run->frequency),
        };

        if ($gross === null || $gross <= 0) {
            throw new \InvalidArgumentException(
                'Cannot compute a payslip without a gross — provide hours, a rate, a salary or an override.'
            );
        }

        $payg = $this->withholding($employee, $gross, $run->frequency);
        $super = $this->superContribution($employee, $gross, $run->payment_date);

        return [
            'hours' => $hours,
            'gross' => round($gross, 2),
            'payg_withheld' => $payg,
            'super' => $super,
            'net_pay' => round($gross - $payg, 2),
        ];
    }

    public function createRun(array $data): PayRun
    {
        return DB::transaction(function () use ($data) {
            $run = PayRun::create([
                'entity_id' => IfrsPosting::resolveEntity()->id,
                'period_start' => Carbon::parse($data['period_start']),
                'period_end' => Carbon::parse($data['period_end']),
                'payment_date' => Carbon::parse($data['payment_date']),
                'frequency' => $data['frequency'],
                'notes' => $data['notes'] ?? null,
            ]);

            // Serialise PSI-residual seeding on the entity row — the
            // same lock process() takes for its staleness check.
            // Without it, two concurrent runs read the same
            // reservation state before either payslip lands and both
            // seed the full remainder.
            DB::table('ifrs_entities')->where('id', $run->entity_id)->lockForUpdate()->first();

            // Seed a payslip for every active employee whose defaults
            // can be computed — salary staff anywhere, a psi_residual
            // director on a quarterly run; hourly staff get theirs as
            // hours are entered, and gated payees are skipped until
            // the gate opens.
            foreach (Employee::where('entity_id', $run->entity_id)->where('status', Employee::STATUS_ACTIVE)->get() as $employee) {
                try {
                    $this->addPayslip($run, $employee);
                } catch (\InvalidArgumentException) {
                    continue; // needs hours — skipped until entered
                }
            }

            return $run->refresh();
        });
    }

    /**
     * Add or refresh an employee's payslip on a draft run (one per
     * employee per run). The deduction is a post-tax recovery out of
     * net pay — an advance being paid back — and needs no manual
     * intervention: an unspecified deduction (null, the form's blank
     * field) defaults to whatever the employee still owes on their
     * advances, capped at net pay; an explicit amount (0 included —
     * the escape hatch that postpones recovery to a later run) is
     * used exactly as given. It must leave net pay non-negative, or
     * nothing is saved. Resubmitting an existing payslip keeps its
     * stored hours, gross override and notes when the fields are left
     * blank, so a deduction-only resubmit neither drops the hours an
     * hourly payslip was built on nor silently reverts an overridden
     * gross to the basis default. The edit serialises against
     * processing under the run's row lock, so a payslip can never
     * change between process()'s sums and its journals.
     */
    public function addPayslip(PayRun $run, Employee $employee, ?float $hours = null, ?float $grossOverride = null, ?float $deduction = null, ?string $notes = null): Payslip
    {
        return DB::transaction(function () use ($run, $employee, $hours, $grossOverride, $deduction, $notes) {
            // The authoritative instance under its own row lock — the
            // outer status check alone could read a stale model while
            // process() commits.
            $run = PayRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->isProcessed()) {
                throw new \InvalidArgumentException('This pay run is already processed — reverse it to edit.');
            }

            // A resubmit updates the stored payslip; hours, the gross
            // override and notes left blank keep their stored values,
            // so the deduction-only resubmit the screen promises
            // neither drops the hours an hourly payslip was built on
            // nor silently reverts an overridden gross to the basis
            // default (which would change what the run pays).
            $existing = Payslip::where('pay_run_id', $run->id)
                ->where('employee_id', $employee->id)
                ->first();
            if ($existing !== null) {
                $hours = $hours ?? ($existing->hours !== null ? (float) $existing->hours : null);
                $grossOverride = $grossOverride ?? ($existing->gross_override !== null ? (float) $existing->gross_override : null);
                $notes = $notes ?? $existing->notes;
            }

            $figures = $this->computePayslip($employee, $run, $hours, $grossOverride);
            $figures['gross_override'] = $grossOverride;

            $deductionAuto = $deduction === null;
            if ($deductionAuto) {
                // The auto default caps at net pay — the remainder of
                // a larger debt waits for the next run. An explicit
                // amount never caps silently: an over-deduction must
                // refuse below, not quietly under-recover.
                $deduction = min($this->outstandingAdvanceTotal($run, $employee), $figures['net_pay']);
            }
            $deduction = round(max(0.0, $deduction), 2);
            $figures['net_pay'] = round($figures['net_pay'] - $deduction, 2);

            if ($figures['net_pay'] < 0) {
                // User-facing: the controller flashes exception messages
                // on this screen's path.
                throw new \InvalidArgumentException(
                    __('payroll.runs.error_deduction_net')
                );
            }

            return Payslip::updateOrCreate(
                ['pay_run_id' => $run->id, 'employee_id' => $employee->id],
                $figures + [
                    'deduction' => $deduction,
                    // Auto deductions are revalidated at processing
                    // (an advance recorded since this payslip was
                    // built still lands); explicit ones never are.
                    'deduction_auto' => $deductionAuto,
                    'is_closely_linked' => (bool) $employee->is_closely_linked,
                    'is_personal_services' => (bool) $employee->is_personal_services,
                    'notes' => $notes,
                ],
            );
        });
    }

    /**
     * Re-derive every auto-deducting payslip's deduction from the
     * employee's current outstanding advances, capped at the
     * payslip's own net — called under process()'s locks so a debt
     * recorded after the payslip was built still lands on the run.
     * Payslips whose figure is unchanged are left untouched.
     */
    protected function refreshAutoDeductions(PayRun $run): void
    {
        foreach ($run->payslips()->where('deduction_auto', true)->get() as $payslip) {
            $net = round((float) $payslip->gross - (float) $payslip->payg_withheld, 2);
            $deduction = round(min($this->outstandingAdvanceTotal($run, $payslip->employee), $net), 2);

            if (abs($deduction - (float) $payslip->deduction) < 0.005) {
                continue;
            }

            $payslip->forceFill([
                'deduction' => $deduction,
                'net_pay' => round($net - $deduction, 2),
            ])->save();
        }
    }

    /**
     * What the employee still owes on their advances, for the
     * unspecified-deduction default. The advance storage can lag a
     * migration behind the code — nothing is owed then. Any other
     * failure propagates: masking it as "nothing owed" would
     * silently skip recoveries.
     */
    protected function outstandingAdvanceTotal(PayRun $run, Employee $employee): float
    {
        if (! Schema::hasTable('employee_advances')) {
            return 0.0;
        }

        return round((float) EmployeeAdvance::query()
            ->where('entity_id', $run->entity_id)
            ->where('employee_id', $employee->id)
            ->outstanding()
            ->get()
            ->sum(fn (EmployeeAdvance $advance) => $advance->outstandingAmount()), 2);
    }

    /**
     * Process a draft run: post the three journals and stamp the run.
     * Locked or closed payment dates refuse before anything posts. The
     * run is re-read and its totals summed under the transaction's
     * locks — one authoritative snapshot for the journals, the
     * deduction allocation and the processed stamp, so a draft edit
     * can never slip between the reads. A deduction that absorbs the
     * whole net posts no payment journal (nothing leaves the bank);
     * the run then carries a null payment transaction id.
     */
    public function process(PayRun $run): PayRun
    {
        if ($run->isProcessed()) {
            throw new \InvalidArgumentException('This pay run is already processed.');
        }

        if ($run->payslips()->count() === 0) {
            throw new \InvalidArgumentException('Add at least one payslip before processing.');
        }

        $entity = IfrsPosting::resolveEntity();
        $this->assertDatePostable($run->payment_date, $entity, 'payment date');

        return DB::transaction(function () use ($run, $entity) {
            // The authoritative instance under its own row lock: a
            // request racing another process/reverse re-reads the
            // pointers this instance actually owns, never the stale
            // copies a caller's model may hold.
            $current = PayRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($current->isProcessed()) {
                throw new \InvalidArgumentException('This pay run is already processed.');
            }

            // The entity-row lock createRun's seeding and the BAS
            // settlement take, held to commit: concurrent runs
            // serialise here, so the sums below and the advance
            // allocations (and the PSI staleness check inside) can
            // never interleave a read-modify-write.
            Entity::withoutGlobalScope(EntityScope::class)
                ->whereKey($entity->id)
                ->lockForUpdate()
                ->first();

            // An advance recorded after a payslip was built still
            // flows onto the run: the auto deductions are re-derived
            // here, under the locks and before the sums, so the
            // journals, the allocations and the stamp all see the one
            // refreshed snapshot. Explicit amounts (0 included — the
            // deliberate postponement) are never adjusted.
            $this->refreshAutoDeductions($current);

            // The posting figures are summed under the locks, not
            // before the transaction: a draft edit committing early
            // would otherwise leave the journals and the allocations
            // disagreeing about the same payslips.
            $gross = round((float) $current->payslips()->sum('gross'), 2);
            $payg = round((float) $current->payslips()->sum('payg_withheld'), 2);
            $super = round((float) $current->payslips()->sum('super'), 2);
            $deduction = round((float) $current->payslips()->sum('deduction'), 2);
            $net = round($gross - $payg - $deduction, 2);

            // A psi_residual payslip was computed when it was seeded;
            // the requirement may have moved since (another run
            // processed, a run reversed, an invoice cancelled). Under
            // the same entity lock as seeding, refuse one that now
            // exceeds the remainder.
            $this->assertPsiResidualsWithinRemainder($current, $entity);

            $wages = $this->account($entity, 'wages_expense');
            $superExpense = $this->accountOrCreate($entity, 'super_expense', Account::OPERATING_EXPENSE, 'Superannuation Expense');
            $paygAccount = $this->account($entity, 'payg_withholding');
            $superPayable = $this->account($entity, 'super_payable');
            $wagesPayable = $this->accountOrCreate($entity, 'wages_payable', Account::CURRENT_LIABILITY, 'Wages Payable');
            $advances = $this->accountOrCreate($entity, 'employee_advances', Account::RECEIVABLE, 'Employee Advances');
            $bank = $this->account($entity, 'bank');

            // The recovery plan first: which advances this run's
            // deductions pay back — the accrual's advance legs credit
            // each one's own receivable account (stored on the
            // advance), so a config override mid-flight cannot mark a
            // debt recovered while its original receivable lingers.
            $allocations = $this->planDeductions($current);

            // 1. Wages accrual: Dr Salaries & Wages (gross) against the
            //    withheld PAYG, the net owed to employees, and any
            //    advances a deduction is paying back.
            $accrual = $this->postJournal($current, $entity, $wages, false, array_merge(
                [[$paygAccount, $payg], [$wagesPayable, $net]],
                $this->advanceCreditLegs($entity, $allocations, $deduction, $advances),
            ), 'ACC');

            // 2. Super accrual: Dr Superannuation Expense / Cr payable.
            $superJournal = $super > 0 ? $this->postJournal($current, $entity, $superExpense, false, [
                [$superPayable, $super],
            ], 'SUP') : null;

            // 3. Payment: Dr Wages Payable / Cr Bank for the net —
            //    skipped when a deduction absorbed it all (a
            //    zero-leg journal cannot post).
            $payment = $net > 0 ? $this->postJournal($current, $entity, $bank, true, [
                [$wagesPayable, $net],
            ], 'PAY') : null;

            $this->applyAllocations($allocations);

            $current->forceFill([
                'status' => PayRun::STATUS_PROCESSED,
                'ifrs_transaction_id' => $accrual->id,
                'ifrs_super_transaction_id' => $superJournal?->id,
                'ifrs_payment_transaction_id' => $payment?->id,
                'processed_at' => now(),
                'processed_by' => auth()->id(),
            ])->save();

            Log::info('Pay run processed', [
                'pay_run_id' => $current->id,
                'gross' => $gross,
                'payg' => $payg,
                'super' => $super,
                'deduction' => $deduction,
                'net' => $net,
            ]);

            // The caller keeps its own instance — bring it in step
            // with what committed, so a process-then-reverse on the
            // same model reads the pointers just posted.
            $run->refresh();

            return $run;
        });
    }

    /**
     * Compute (not persist) this run's recovery plan: each deducting
     * payslip's deduction applied to that employee's outstanding
     * advances, oldest first. A deduction with no advance behind it
     * (a recovery typed by hand) plans nothing — the ledger leg is
     * the accounting truth either way.
     *
     * @return list<array{payslip: Payslip, advance: EmployeeAdvance, amount: float}>
     */
    protected function planDeductions(PayRun $run): array
    {
        $plan = [];
        foreach ($run->payslips()->where('deduction', '>', 0)->get() as $payslip) {
            $capacity = (float) $payslip->deduction;
            foreach ($this->outstandingAdvances($run, $payslip) as $advance) {
                if ($capacity <= 0) {
                    break;
                }

                $applied = min($capacity, $advance->outstandingAmount());
                $plan[] = ['payslip' => $payslip, 'advance' => $advance, 'amount' => $applied];
                $capacity -= $applied;
            }
        }

        return $plan;
    }

    /**
     * Persist the plan: each application row (so the reversal
     * releases exactly what this run recovered) and the advance's
     * running recovered_amount.
     *
     * @param  list<array{payslip: Payslip, advance: EmployeeAdvance, amount: float}>  $plan
     */
    protected function applyAllocations(array $plan): void
    {
        foreach ($plan as $allocation) {
            $allocation['advance']->forceFill([
                'recovered_amount' => round((float) $allocation['advance']->recovered_amount + $allocation['amount'], 2),
            ])->save();
            AdvanceApplication::create([
                'advance_id' => $allocation['advance']->id,
                'payslip_id' => $allocation['payslip']->id,
                'amount' => $allocation['amount'],
            ]);
        }
    }

    /**
     * The accrual's advance legs: each planned recovery credited to
     * the advance's own account, and the unallocated remainder of the
     * run's deductions (typed-by-hand recoveries, advances without a
     * stored account) to the currently configured one.
     *
     * @param  list<array{payslip: Payslip, advance: EmployeeAdvance, amount: float}>  $plan
     * @return list<array{0: Account, 1: float}>
     */
    protected function advanceCreditLegs(Entity $entity, array $plan, float $deduction, Account $configured): array
    {
        $byAccount = [];
        $allocated = 0.0;
        foreach ($plan as $allocation) {
            $accountId = $allocation['advance']->ifrs_account_id ?: $configured->id;
            $byAccount[$accountId] = round(($byAccount[$accountId] ?? 0) + $allocation['amount'], 2);
            $allocated = round($allocated + $allocation['amount'], 2);
        }

        $remainder = round($deduction - $allocated, 2);
        if ($remainder >= 0.005) {
            $byAccount[$configured->id] = round(($byAccount[$configured->id] ?? 0) + $remainder, 2);
        }

        $legs = [];
        foreach ($byAccount as $accountId => $amount) {
            // The stored account cannot have left the entity's chart
            // (journals still post to it); the configured one stands
            // in should a hand-crafted row claim otherwise.
            $account = Account::where('entity_id', $entity->id)->whereKey($accountId)->first() ?? $configured;
            $legs[] = [$account, $amount];
        }

        return $legs;
    }

    /**
     * The mirror of allocateDeductions() for a reversal: release the
     * applications this run's payslips recorded — the exact amounts
     * the run applied, never the payslip's whole deduction, which can
     * exceed what was allocated (a hand-typed deduction later
     * reversed would otherwise strip a later run's recovery).
     */
    protected function releaseDeductions(PayRun $run): void
    {
        $payslipIds = $run->payslips()->pluck('id');

        AdvanceApplication::query()
            ->whereIn('payslip_id', $payslipIds)
            ->with('advance')
            ->get()
            ->each(function (AdvanceApplication $application) {
                $advance = $application->advance;
                $advance->forceFill([
                    'recovered_amount' => round(max(0.0, (float) $advance->recovered_amount - (float) $application->amount), 2),
                ])->save();
                $application->delete();
            });
    }

    /**
     * @return list<EmployeeAdvance>
     */
    protected function outstandingAdvances(PayRun $run, Payslip $payslip): array
    {
        return EmployeeAdvance::query()
            ->where('entity_id', $run->entity_id)
            ->where('employee_id', $payslip->employee_id)
            ->outstanding()
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * One journal per call: the main account on its side, the legs on
     * the other (the package's JournalEntry shape — same as the
     * dividend and settlement postings). Zero legs drop out.
     *
     * @param  list<array{0: Account, 1: float}>  $legs
     */
    protected function postJournal(PayRun $run, Entity $entity, Account $main, bool $credited, array $legs, string $suffix): JournalEntry
    {
        IfrsPosting::ensureReportingPeriod($run->payment_date, $entity);

        $journal = new JournalEntry([
            'transaction_date' => IfrsPosting::transactionDate($run->payment_date, $entity),
            'account_id' => $main->id,
            'credited' => $credited,
            'entity_id' => $entity->id,
            // Carried explicitly: a bank main account defaults the
            // currency, but a line-item bank needs it up front.
            'currency_id' => $entity->currency_id,
            'narration' => 'Payroll — '.$run->label(),
            'reference' => 'PAYROLL-'.$run->id.'-'.$suffix,
        ]);

        foreach ($legs as [$account, $amount]) {
            if ($amount <= 0) {
                continue;
            }

            // Persisted before addLineItem(): unsaved items share a
            // null id and the package silently drops all but the first.
            $line = LineItem::create([
                'account_id' => $account->id,
                'amount' => $amount,
                'quantity' => 1,
                'entity_id' => $entity->id,
            ]);
            $journal->addLineItem($line);
        }

        $journal->post();

        return $journal;
    }

    /**
     * Resolve a seeded payroll ledger account by its configured code.
     */
    protected function account(Entity $entity, string $key): Account
    {
        $code = config("payroll.accounts.{$key}");

        $account = Account::where('entity_id', $entity->id)->where('code', $code)->first();

        if (! $account) {
            throw new \InvalidArgumentException(
                "The payroll {$key} account (code {$code}) does not exist for this entity."
            );
        }

        return $account;
    }

    /**
     * Like account(), but creates the account on first use so existing
     * installs pick up payroll additions without reseeding.
     */
    protected function accountOrCreate(Entity $entity, string $key, int|string $accountType, string $name): Account
    {
        $code = config("payroll.accounts.{$key}");

        return Account::firstOrCreate(
            ['entity_id' => $entity->id, 'code' => $code],
            [
                'account_type' => $accountType,
                'name' => $name,
                'currency_id' => $entity->currency_id,
            ],
        );
    }

    /**
     * Reverse a processed run: mirror the three journals back out and
     * return the run to draft (payslips kept for editing). The
     * advances its deductions absorbed return to outstanding. The
     * optional expectedAccrualId is the optimistic-target guard: the
     * processing cycle the reversal decision was made about (the
     * accrual journal the form rendered — one id per cycle, unlike a
     * timestamp that two same-second cycles share). When the run was
     * reversed and reprocessed since, the current cycle is a
     * DIFFERENT one and the reversal refuses rather than undo
     * journals the decision never saw.
     */
    public function reverse(PayRun $run, ?int $expectedAccrualId = null): PayRun
    {
        if (! $run->isProcessed()) {
            throw new \InvalidArgumentException('Only processed runs can be reversed.');
        }

        $entity = IfrsPosting::resolveEntity();
        $this->assertDatePostable($run->payment_date, $entity, 'payment date');

        return DB::transaction(function () use ($run, $expectedAccrualId) {
            // The authoritative instance under its own row lock: the
            // journal pointers and the advance allocations a reversal
            // touches must be the same processing instance — a request
            // whose model predates a reverse-and-reprocess must never
            // mirror the old journals while releasing the new cycle's
            // recoveries.
            $current = PayRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! $current->isProcessed()) {
                throw new \InvalidArgumentException('Only processed runs can be reversed.');
            }

            if ($expectedAccrualId !== null && (int) $current->ifrs_transaction_id !== $expectedAccrualId) {
                // User-facing: the controller flashes exception
                // messages on this screen's path.
                throw new \InvalidArgumentException(__('payroll.runs.error_stale_cycle'));
            }

            // The same entity-row lock process() holds: a reversal's
            // release of advance applications serialises against any
            // concurrent run allocating them.
            Entity::withoutGlobalScope(EntityScope::class)
                ->whereKey($current->entity_id)
                ->lockForUpdate()
                ->first();

            foreach (['ifrs_payment_transaction_id', 'ifrs_super_transaction_id', 'ifrs_transaction_id'] as $column) {
                if ($current->{$column}) {
                    IfrsPosting::reverseTransaction(
                        (int) $current->{$column},
                        'Reversal of '.$current->label(),
                        'PAYROLL-'.$current->id.'-REV',
                        throw: true,
                    );
                }
            }

            // The mirrored journals take the deduction legs back out,
            // so the advances they absorbed return to outstanding.
            $this->releaseDeductions($current);

            $current->forceFill([
                'status' => PayRun::STATUS_DRAFT,
                'ifrs_transaction_id' => null,
                'ifrs_super_transaction_id' => null,
                'ifrs_payment_transaction_id' => null,
                'processed_at' => null,
                'processed_by' => null,
            ])->save();

            Log::info('Pay run reversed', ['pay_run_id' => $current->id]);

            // The caller keeps its own instance — bring it in step
            // with what committed.
            $run->refresh();

            return $run;
        });
    }

    /**
     * Refuse posting into a closed IFRS year or a locked app period —
     * the same guards the dividend/BAS flows apply.
     */
    protected function assertDatePostable($date, Entity $entity, string $label): void
    {
        $date = Carbon::parse($date);

        if ($this->locks->isDateLocked($date)) {
            throw new \InvalidArgumentException("The {$label} falls in a locked period ({$date->toDateString()}).");
        }

        if ($this->locks->isDateBlocked($date, $entity)) {
            throw new \InvalidArgumentException(
                $this->locks->dateBlockedMessage($date, $entity)
                ?? "The {$label} falls in a closed financial year ({$date->toDateString()})."
            );
        }
    }
}
