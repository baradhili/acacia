<?php

namespace Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Rules\AuNumber;
use App\Services\IfrsPosting;
use Illuminate\Http\Request;
use Modules\Payroll\Models\Employee;
use Modules\Payroll\Models\EmployeeAdvance;
use Modules\Payroll\Services\PayrollReportService;
use Modules\Payroll\Services\PayrollService;

/**
 * Payroll employee master data: pay basis and rates, tax treatment
 * (TFN, tax-free threshold → the NAT 1004 scale), super, and the
 * closely-linked / personal-services markers. Admin/accountant only
 * (route middleware).
 */
class PayrollEmployeeController extends Controller
{
    /**
     * The payee list with the tax and super still owed on each
     * payee's behalf. Owed is a ledger balance, so the column only
     * renders when an entity resolves — resolveEntity() lends the
     * first entity (the pay run processing fallback), so only a
     * fresh instance with no entities at all sees the list without
     * it.
     */
    public function index(PayrollReportService $reports)
    {
        $entity = IfrsPosting::resolveEntity();

        return view('payroll.employees.index', [
            'employees' => Employee::with('user')->orderBy('name')->get(),
            'owed' => $entity === null ? null : $reports->owed($entity)['employees'],
        ]);
    }

    public function create()
    {
        return view('payroll.employees.form', ['employee' => new Employee]);
    }

    public function store(Request $request)
    {
        Employee::create($this->validated($request) + [
            'entity_id' => IfrsPosting::resolveEntity()->id,
        ]);

        return redirect()->route('payroll.employees.index')->with('success', 'Employee added.');
    }

    /**
     * Read-only payee view: the payroll master data, then the payee's
     * own report — the PAYG and super still owed on their behalf with
     * the pay runs behind it, and their wage payments for a chosen
     * financial year (?fy; null when no entity resolves, as on
     * index) — then the skills and resumes panels the other modules
     * slot in below it (guarded includes in the view — nothing
     * cross-module here). The SG rate in force today is passed so a
     * payee without a custom super rate shows the default payroll
     * would apply.
     */
    public function show(Request $request, Employee $employee, PayrollService $payroll, PayrollReportService $reports)
    {
        $entity = IfrsPosting::resolveEntity();
        $fy = $request->query('fy');

        return view('payroll.employees.show', [
            'employee' => $employee->load('user'),
            'sgRate' => $payroll->sgRate(now()),
            'report' => $entity === null ? null : $reports->employeeReport($entity, $employee, is_numeric($fy) ? (int) $fy : null),
        ]);
    }

    public function edit(Employee $employee)
    {
        return view('payroll.employees.form', ['employee' => $employee]);
    }

    public function update(Request $request, Employee $employee)
    {
        $employee->update($this->validated($request));

        return redirect()->route('payroll.employees.index')->with('success', 'Employee updated.');
    }

    public function destroy(Employee $employee)
    {
        if ($employee->payslips()->exists()) {
            return redirect()->route('payroll.employees.index')
                ->with('error', 'This payee has payslips — set them inactive instead of deleting.');
        }

        // An advance is a live debt the books still carry (Dr Employee
        // Advances) — deleting the payee would orphan it with nobody to
        // recover it from. The migration restricts the delete too; this
        // is the message the restriction deserves. The advance storage
        // can lag a migration behind the code: degrade to allowing the
        // delete rather than failing it.
        if (class_exists(EmployeeAdvance::class) && rescue(fn () => $employee->advances()->exists(), false, false)) {
            return redirect()->route('payroll.employees.index')
                ->with('error', __('payroll.employees.error_advance_delete'));
        }

        $employee->delete();

        return redirect()->route('payroll.employees.index')->with('success', 'Employee deleted.');
    }

    protected function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'tfn' => ['nullable', new AuNumber('tfn')],
            'employment_type' => ['required', 'in:employee,director,contractor'],
            'labour_only' => ['boolean'],
            'payment_basis' => ['required', 'in:hourly,salary,psi_residual'],
            'hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'annual_salary' => ['nullable', 'numeric', 'min:0'],
            'tax_free_threshold' => ['boolean'],
            'super_rate' => ['nullable', 'numeric', 'min:0', 'max:0.5'],
            'super_fund' => ['nullable', 'string', 'max:255'],
            'super_member_id' => ['nullable', 'string', 'max:50'],
            'is_closely_linked' => ['boolean'],
            'is_personal_services' => ['boolean'],
            'notes' => ['nullable', 'string'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'status' => ['required', 'in:active,inactive'],
        ]);
    }
}
