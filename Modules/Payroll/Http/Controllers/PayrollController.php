<?php

namespace Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Payroll\Models\Employee;
use Modules\Payroll\Models\EmployeeAdvance;
use Modules\Payroll\Models\PayRun;
use Modules\Payroll\Models\Payslip;
use Modules\Payroll\Services\PayrollService;

/**
 * Pay runs: create a run over a pay period, build its payslips (gross
 * from hours × rate, salary apportionment, or an override; PAYG
 * withheld per the employee's ATO scale; super on ordinary earnings),
 * then process — which posts the accrual and payment journals — or
 * reverse a processed run. Admin/accountant only (route middleware).
 */
class PayrollController extends Controller
{
    public function __construct(protected PayrollService $payroll) {}

    public function index()
    {
        $runs = PayRun::with('payslips')
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->get();

        return view('payroll.index', ['runs' => $runs]);
    }

    public function create()
    {
        return view('payroll.create', [
            'employees' => Employee::where('status', Employee::STATUS_ACTIVE)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'frequency' => ['required', Rule::in(PayRun::FREQUENCIES)],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'payment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $run = $this->payroll->createRun($validated);

        return redirect()->route('payroll.runs.show', $run)
            ->with('success', 'Pay run created — review the payslips before processing.');
    }

    public function show(PayRun $run)
    {
        $run->load('payslips.employee');

        // Everyone active, not just those missing from the run:
        // addPayslip is updateOrCreate, so re-submitting an on-run
        // employee (labelled below) refreshes their payslip — the
        // path for adding a deduction to a seeded payslip.
        $employees = Employee::where('status', Employee::STATUS_ACTIVE)
            ->orderBy('name')
            ->get();

        return view('payroll.show', [
            'run' => $run,
            'totals' => [
                'gross' => (float) $run->payslips->sum('gross'),
                'payg' => (float) $run->payslips->sum('payg_withheld'),
                'super' => (float) $run->payslips->sum('super'),
                'net' => round((float) $run->payslips->sum('gross')
                    - (float) $run->payslips->sum('payg_withheld')
                    - (float) $run->payslips->sum('deduction'), 2),
            ],
            'employees' => $employees,
            // Who still owes an advance, by employee id — the add-form
            // hint that says what a deduction should recover. The
            // advance storage can lag a migration behind the code
            // (module updated, migrations pending): degrade to an
            // empty hint rather than failing the screen.
            'outstandingAdvances' => rescue(
                fn () => EmployeeAdvance::query()
                    ->where('entity_id', $run->entity_id)
                    ->outstanding()
                    ->with('employee:id,name')
                    ->get()
                    ->groupBy('employee_id'),
                collect(),
                false,
            ),
        ]);
    }

    /**
     * Add one employee's payslip to a draft run. hours and gross are
     * both optional; when both arrive, gross overrides the hours-based
     * calculation while hours remain recorded. The deduction (an
     * advance recovery, typically) is optional too. An absent optional
     * field never reaches the validated array, so the isset guards —
     * not the nullable rule — keep the hours-only path from reading a
     * missing key.
     */
    public function addPayslip(Request $request, PayRun $run)
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'hours' => ['nullable', 'numeric', 'min:0'],
            'gross' => ['nullable', 'numeric', 'min:0'],
            'deduction' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $employee = Employee::findOrFail($validated['employee_id']);

        try {
            $this->payroll->addPayslip(
                $run,
                $employee,
                isset($validated['hours']) ? (float) $validated['hours'] : null,
                isset($validated['gross']) ? (float) $validated['gross'] : null,
                isset($validated['deduction']) ? (float) $validated['deduction'] : null,
                $validated['notes'] ?? null,
            );
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('payroll.runs.show', $run)->with('error', $e->getMessage());
        }

        return redirect()->route('payroll.runs.show', $run)->with('success', 'Payslip added for '.$employee->name.'.');
    }

    /**
     * Remove a payslip from a draft run. The payslip must belong to
     * THIS run (the route's pairing is not enforced by binding, and a
     * wrong-parent delete would cascade away another run's advance
     * applications without releasing their recoveries), and the
     * deletion serialises against processing under the run's row
     * lock.
     */
    public function removePayslip(Request $request, PayRun $run, Payslip $payslip)
    {
        return DB::transaction(function () use ($run, $payslip) {
            // The authoritative instance under its row lock: a
            // concurrent process()/reverse() commits either fully
            // before or fully after this deletion, never between its
            // reads.
            $run = PayRun::whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($payslip->pay_run_id !== $run->id) {
                return redirect()->route('payroll.runs.show', $run)
                    ->with('error', __('payroll.runs.error_foreign_payslip'));
            }

            if ($run->isProcessed()) {
                return redirect()->route('payroll.runs.show', $run)
                    ->with('error', 'This pay run is already processed — reverse it to edit.');
            }

            $payslip->delete();

            return redirect()->route('payroll.runs.show', $run)->with('success', 'Payslip removed.');
        });
    }

    public function process(Request $request, PayRun $run)
    {
        try {
            $this->payroll->process($run);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('payroll.runs.show', $run)->with('error', $e->getMessage());
        }

        return redirect()->route('payroll.runs.show', $run)
            ->with('success', 'Pay run processed — wages, PAYG withholding, super and the net payment are on the ledger.');
    }

    public function reverse(Request $request, PayRun $run)
    {
        try {
            // The optimistic-target guard: reverse the cycle the form
            // rendered, never one that landed since.
            $expectedAccrual = $request->input('expected_accrual_id');
            $this->payroll->reverse($run, $expectedAccrual !== null ? (int) $expectedAccrual : null);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('payroll.runs.show', $run)->with('error', $e->getMessage());
        }

        return redirect()->route('payroll.runs.show', $run)
            ->with('success', 'Pay run reversed — the run is back to draft and the ledger restored.');
    }

    /**
     * Delete a draft run and its payslips. The status re-check runs
     * under the run's row lock: a process() committing after an
     * unlocked draft check would cascade this delete through the
     * payslips and their advance applications — erasing the only
     * record of which advances were recovered while the journals and
     * recovered balances stay.
     */
    public function destroy(Request $request, PayRun $run)
    {
        return DB::transaction(function () use ($run) {
            $run = PayRun::whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($run->isProcessed()) {
                return redirect()->route('payroll.runs.show', $run)
                    ->with('error', 'Reverse the run before deleting it.');
            }

            $run->delete();

            return redirect()->route('payroll.index')->with('success', 'Draft pay run deleted.');
        });
    }
}
