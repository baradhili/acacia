<?php

namespace Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Services\IfrsPosting;
use IFRS\Models\Entity;
use Illuminate\Http\Request;
use Modules\Payroll\Services\PayrollReportService;

/**
 * The entity-wide wage report behind the Reports menu: every payee's
 * wages for a financial year beside the tax and super still owed on
 * their behalf, drilling into each payee's view (where their own
 * report renders). Admin/accountant only (route middleware) — payroll
 * figures stay behind the module's gate even though the rest of the
 * Reports menu is open to all signed-in staff. The figures are
 * PayrollReportService's; this class only picks the financial year.
 */
class PayrollReportController extends Controller
{
    public function __construct(protected PayrollReportService $reports) {}

    /** The entity-wide report: Reports → Wage payments. */
    public function index(Request $request)
    {
        return view('payroll.reports.index', [
            'report' => $this->reports->entityReport($this->entity(), $this->year($request)),
        ]);
    }

    /**
     * The reporting entity. The 'entity' middleware has already refused
     * an entity-less user — the owed figures are ledger balances — so
     * the abort only narrows the nullable resolve to a type.
     */
    protected function entity(): Entity
    {
        return IfrsPosting::resolveEntity() ?? abort(404);
    }

    /** The requested financial year, or null for the report's default. */
    protected function year(Request $request): ?int
    {
        $fy = $request->query('fy');

        return is_numeric($fy) ? (int) $fy : null;
    }
}
