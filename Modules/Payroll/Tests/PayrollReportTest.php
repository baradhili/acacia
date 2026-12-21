<?php

namespace Modules\Payroll\Tests;

use App\Models\User;
use App\Services\IfrsPosting;
use App\Services\OpeningBalances;
use Carbon\Carbon;
use Database\Seeders\IFRSSeeder;
use IFRS\Models\Account;
use IFRS\Models\Entity;
use IFRS\Models\LineItem;
use IFRS\Transactions\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Payroll\Models\Employee;
use Modules\Payroll\Models\PayRun;
use Modules\Payroll\Services\PayrollReportService;
use Modules\Payroll\Services\PayrollService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Tax and super owed, and the wage reports. Owed is the ledger's
 * answer: the liability account's balance, allocated to payees oldest
 * pay day first (PayrollReportService) — so these tests remit against
 * the accounts directly, the way a BAS settlement or a bank-feed
 * payroll liability payment does, and check what each payee is left
 * owing. Ledger expectations build on PayrollTest's Jane: 76h × $50 =
 * $3,800 gross, PAYG $854, super $456 at the 12% SG rate (11.5%
 * before 1 July 2026: $437).
 */
class PayrollReportTest extends TestCase
{
    use RefreshDatabase;

    protected Entity $entity;

    protected PayrollService $payroll;

    protected PayrollReportService $reports;

    protected function setUp(): void
    {
        parent::setUp();

        // Mid-FY 2026, after every pay day the tests use.
        $this->travelTo(Carbon::parse('2026-10-15 09:00'));

        foreach (['admin', 'accountant', 'staff', 'client'] as $role) {
            Role::firstOrCreate(['name' => $role]);
        }

        $this->seed(IFRSSeeder::class);

        $this->entity = IfrsPosting::resolveEntity();
        $this->payroll = app(PayrollService::class);
        $this->reports = app(PayrollReportService::class);
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    protected function admin(): User
    {
        return tap(User::factory()->create(['entity_id' => $this->entity->id]))->assignRole('admin');
    }

    protected function staff(): User
    {
        return tap(User::factory()->create(['entity_id' => $this->entity->id]))->assignRole('staff');
    }

    /**
     * An admin with no entity, on a fresh instance. The user observer
     * resolves an entity for the payee it seeds and lends it onto the
     * very model it was handed — the in-memory relation
     * IfrsPosting::resolveEntity() sets — so the instance the factory
     * returned would not be the entity-less user a real login is.
     */
    protected function entityLessAdmin(): User
    {
        $user = tap(User::withoutEvents(fn () => User::factory()->create(['entity_id' => null])))->assignRole('admin');

        return $user->fresh();
    }

    protected function employee(array $overrides = []): Employee
    {
        return Employee::create(array_merge([
            'entity_id' => $this->entity->id,
            'name' => 'Jane Worker',
            'tfn' => '123456782',
            'employment_type' => Employee::TYPE_EMPLOYEE,
            'payment_basis' => Employee::BASIS_HOURLY,
            'hourly_rate' => 50,
            'tax_free_threshold' => true,
        ], $overrides));
    }

    /** A processed fortnightly run paying $employee for $hours on $payDate. */
    protected function pay(Employee $employee, string $payDate, float $hours = 76): PayRun
    {
        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => Carbon::parse($payDate)->subDays(13)->toDateString(),
            'period_end' => Carbon::parse($payDate)->subDay()->toDateString(),
            'payment_date' => $payDate,
        ]);

        $this->payroll->addPayslip($run, $employee, $hours);
        $this->payroll->process($run);

        return $run->refresh();
    }

    /**
     * Post Dr $debitCode / Cr $creditCode today. A remittance is
     * journal(2210, 320, …) — Dr the payable / Cr bank — the shape of
     * both a BAS settlement and a bank-feed payroll liability payment,
     * without going through the modules these tests are not about.
     */
    protected function journal(int $debitCode, int $creditCode, float $amount): void
    {
        IfrsPosting::ensureReportingPeriod(now(), $this->entity);

        $journal = new JournalEntry([
            'transaction_date' => IfrsPosting::transactionDate(now(), $this->entity),
            'account_id' => $this->account($debitCode)->id,
            'credited' => false,
            'entity_id' => $this->entity->id,
            'currency_id' => $this->entity->currency_id,
            'narration' => 'Test journal',
            'reference' => 'TEST-REPORT-'.uniqid(),
        ]);
        $journal->addLineItem(LineItem::create([
            'account_id' => $this->account($creditCode)->id,
            'amount' => $amount,
            'quantity' => 1,
            'entity_id' => $this->entity->id,
        ]));
        $journal->post();
    }

    protected function account(int $code): Account
    {
        return Account::where('entity_id', $this->entity->id)->where('code', $code)->firstOrFail();
    }

    protected function balance(int $code): float
    {
        return OpeningBalances::balanceAt($this->account($code), $this->entity, now());
    }

    public function test_owed_is_the_account_balance_allocated_to_the_oldest_pay_days_first(): void
    {
        $jane = $this->employee();
        // 76h × $40 = $3,040 gross, PAYG $610, super $364.80.
        $sam = $this->employee(['name' => 'Sam Second', 'hourly_rate' => 40]);

        $this->pay($jane, '2026-09-15');
        $this->pay($sam, '2026-09-29');

        // Nothing remitted: each payee owes what their run accrued, and
        // the entity's figure is the account balance.
        $owed = $this->reports->owed($this->entity);
        $this->assertEquals(854.0, $owed['employees'][$jane->id]['payg']);
        $this->assertEquals(456.0, $owed['employees'][$jane->id]['super']);
        $this->assertEquals(610.0, $owed['employees'][$sam->id]['payg']);
        $this->assertEquals(364.8, $owed['employees'][$sam->id]['super']);
        $this->assertEquals(1464.0, $owed['liabilities']['payg']['owed']);
        $this->assertEquals(1464.0, $owed['liabilities']['payg']['accrued']);
        $this->assertEquals(0.0, $owed['liabilities']['payg']['settled']);
        $this->assertEquals(-1464.0, $this->balance(2210));
        $this->assertEquals(820.8, $owed['liabilities']['super']['owed']);
        $this->assertEquals(-820.8, $this->balance(2220));

        // Remitting exactly Jane's withholding — the older accrual —
        // clears Jane and leaves Sam owing his in full: oldest first,
        // not a pro-rata share of everyone's.
        $this->journal(2210, 320, 854.0);

        $owed = $this->reports->owed($this->entity);
        $this->assertEquals(0.0, $owed['employees'][$jane->id]['payg']);
        $this->assertEquals(456.0, $owed['employees'][$jane->id]['super']);
        $this->assertEquals(610.0, $owed['employees'][$sam->id]['payg']);
        $this->assertEquals(854.0, $owed['liabilities']['payg']['settled']);
        $this->assertEquals(610.0, $owed['liabilities']['payg']['owed']);

        // Super is another account: nothing paid, nothing changed.
        $this->assertEquals(820.8, $owed['liabilities']['super']['owed']);

        // A remittance that only partly covers Sam's run leaves the rest.
        $this->journal(2210, 320, 100.0);

        $owed = $this->reports->owed($this->entity);
        $this->assertEquals(510.0, $owed['employees'][$sam->id]['payg']);
        $this->assertEquals(510.0, $owed['liabilities']['payg']['owed']);
    }

    public function test_the_payee_report_lists_the_pay_runs_behind_what_is_owed(): void
    {
        $jane = $this->employee();

        $september = $this->pay($jane, '2026-09-15');
        $october = $this->pay($jane, '2026-10-01');
        $this->journal(2210, 320, 900.0);

        // $900 covers September's $854 in full and $46 of October's.
        $report = $this->reports->employeeReport($this->entity, $jane, null);

        $this->assertEquals(808.0, $report['owed']['payg']);
        $this->assertEquals(912.0, $report['owed']['super']);
        $this->assertSame(2026, $report['fy']);
        $this->assertSame([2026], array_keys($report['years']));

        // A run stays on the breakdown while either liability is
        // unpaid on it — September's PAYG is settled, its super is not.
        $this->assertSame([$september->id, $october->id], array_column($report['outstanding'], 'run_id'));
        [$septemberRow, $octoberRow] = $report['outstanding'];
        $this->assertEquals(0.0, $septemberRow['payg']);
        $this->assertEquals(456.0, $septemberRow['super']);
        $this->assertTrue($october->payment_date->isSameDay($octoberRow['pay_date']));
        $this->assertEquals(808.0, $octoberRow['payg']);
        $this->assertEquals(456.0, $octoberRow['super']);

        // Both runs were paid this financial year — newest first.
        $this->assertSame([$october->id, $september->id], array_column($report['payments'], 'run_id'));
        $this->assertEquals(152.0, $report['totals']['hours']);
        $this->assertEquals(7600.0, $report['totals']['gross']);
        $this->assertEquals(1708.0, $report['totals']['payg']);
        $this->assertEquals(912.0, $report['totals']['super']);
        $this->assertEquals(5892.0, $report['totals']['net']);
    }

    public function test_an_over_remittance_is_a_credit_and_foreign_credit_is_not_attributed(): void
    {
        $jane = $this->employee();
        $this->pay($jane, '2026-09-15');

        // Credit on the PAYG account that no payslip accrued — an
        // opening balance, a manual journal — is owed by nobody.
        $this->journal(5100, 2210, 50.0);

        $owed = $this->reports->owed($this->entity);
        $this->assertEquals(50.0, $owed['liabilities']['payg']['unattributed']);
        $this->assertEquals(854.0, $owed['liabilities']['payg']['owed']);
        $this->assertEquals(854.0, $owed['employees'][$jane->id]['payg']);

        // Paying $500 against $456 of super over-remits by $44.
        $this->journal(2220, 320, 500.0);

        $owed = $this->reports->owed($this->entity);
        $this->assertEquals(44.0, $owed['liabilities']['super']['credit']);
        $this->assertEquals(0.0, $owed['liabilities']['super']['owed']);
        $this->assertEquals(456.0, $owed['liabilities']['super']['settled']);
        $this->assertSame(0.0, $owed['employees'][$jane->id]['super'] ?? 0.0);

        // Her withholding is then remitted in full — but the account
        // still carries the $50 of foreign credit. Credit that lands
        // inside the accruals cannot be told from unpaid accruals: it
        // reads as $50 still owed on the newest pay day, the figure
        // the balance sheet agrees with, and nothing is unattributed.
        $this->journal(2210, 320, 854.0);

        $owed = $this->reports->owed($this->entity);
        $this->assertEquals(50.0, $owed['employees'][$jane->id]['payg']);
        $this->assertEquals(0.0, $owed['employees'][$jane->id]['super']);
        $this->assertEquals(50.0, $owed['liabilities']['payg']['owed']);
        $this->assertEquals(0.0, $owed['liabilities']['payg']['unattributed']);
        $this->assertEquals(804.0, $owed['liabilities']['payg']['settled']);

        // The account cleared, the payee is off the owed list.
        $this->journal(2210, 320, 50.0);

        $this->assertSame([], $this->reports->owed($this->entity)['employees']);
    }

    public function test_only_processed_runs_count(): void
    {
        $jane = $this->employee();

        $draft = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-02',
            'period_end' => '2026-09-15',
            'payment_date' => '2026-09-15',
        ]);
        $this->payroll->addPayslip($draft, $jane, 76);

        // A draft has posted nothing, so there is nothing to remit.
        $this->assertSame([], $this->reports->owed($this->entity)['employees']);
        $this->assertEquals(0.0, $this->reports->owed($this->entity)['liabilities']['payg']['accrued']);

        $this->payroll->process($draft);
        $this->assertEquals(854.0, $this->reports->owed($this->entity)['employees'][$jane->id]['payg']);

        // Reversing the run mirrors the journals out, and owed follows.
        $this->payroll->reverse($draft);
        $this->assertSame([], $this->reports->owed($this->entity)['employees']);
    }

    public function test_a_future_dated_run_joins_the_reports_on_its_pay_day(): void
    {
        $jane = $this->employee();
        $this->pay($jane, '2026-09-15');

        // Nothing rejects processing a run dated after today, but its
        // journals are not in the as-at-now balance — so the reports
        // hold it back rather than let it eat the settled amount that
        // is really Jane's.
        $sam = $this->employee(['name' => 'Sam Future', 'hourly_rate' => 40]);
        $this->pay($sam, '2026-10-31');

        $owed = $this->reports->owed($this->entity);
        $this->assertEquals(854.0, $owed['employees'][$jane->id]['payg']);
        $this->assertEquals(456.0, $owed['employees'][$jane->id]['super']);
        $this->assertArrayNotHasKey($sam->id, $owed['employees']);
        $this->assertEquals(854.0, $owed['liabilities']['payg']['accrued']);

        $report = $this->reports->employeeReport($this->entity, $sam, null);
        $this->assertSame([], $report['payments']);
        $this->assertSame([], $report['outstanding']);

        // Today moves past the pay day: the run is in the balance, and
        // the reports carry it.
        $this->travelTo(Carbon::parse('2026-11-02 09:00'));

        $owed = $this->reports->owed($this->entity);
        $this->assertEquals(610.0, $owed['employees'][$sam->id]['payg']);
        $this->assertEquals(854.0 + 610.0, $owed['liabilities']['payg']['accrued']);
    }

    public function test_an_unresolvable_account_leaves_everything_owed(): void
    {
        $jane = $this->employee();
        $this->pay($jane, '2026-09-15');

        // The configured code moves after posting: nothing is known to
        // be settled, so the accruals all show as owed rather than
        // clearing silently — and the report says why.
        config(['payroll.accounts.super_payable' => 9999]);

        $owed = $this->reports->owed($this->entity);
        $this->assertTrue($owed['liabilities']['super']['missing_account']);
        $this->assertEquals(9999, $owed['liabilities']['super']['code']);
        $this->assertEquals(0.0, $owed['liabilities']['super']['settled']);
        $this->assertEquals(456.0, $owed['liabilities']['super']['owed']);
        $this->assertEquals(456.0, $owed['employees'][$jane->id]['super']);

        // PAYG's account is still where it was configured.
        $this->assertFalse($owed['liabilities']['payg']['missing_account']);
        $this->assertEquals(854.0, $owed['employees'][$jane->id]['payg']);

        $this->actingAs($this->admin())
            ->get(route('payroll.employees.show', $jane))
            ->assertOk()
            ->assertSee('The super payable account (code 9999) is not in the chart of accounts, so nothing is treated as remitted and every accrual shows as owed.');
    }

    public function test_the_payee_view_shows_owed_and_the_financial_year_payments(): void
    {
        $jane = $this->employee();
        $this->pay($jane, '2026-06-15'); // FY 2025, 76h
        $this->pay($jane, '2026-09-15', 38); // FY 2026, $1,900 gross

        // Owed is as at today across every year; payments default to
        // the current financial year.
        $this->actingAs($this->admin())
            ->get(route('payroll.employees.show', $jane))
            ->assertOk()
            ->assertSee('Tax and super still owed')
            ->assertSee('as at 15 Oct 2026')
            ->assertSee('$1,098.00') // PAYG still to remit: $854 + September's $244
            ->assertSee('$665.00') // super: $437 at 11.5% + $228 at 12%
            ->assertSee('15 Jun 2026')
            ->assertSee('15 Sep 2026')
            ->assertSee('$1,900.00')
            ->assertDontSee('$3,800.00')
            ->assertSee('FY 2026 (1 Jul 2026 – 30 Jun 2027)')
            ->assertSee('FY 2025 (1 Jul 2025 – 30 Jun 2026)');

        // The financial year is a query string.
        $this->actingAs($this->admin())
            ->get(route('payroll.employees.show', ['employee' => $jane, 'fy' => 2025]))
            ->assertOk()
            ->assertSee('$3,800.00')
            ->assertDontSee('$1,900.00');

        // A year outside the payee's history falls back to the current one.
        $this->actingAs($this->admin())
            ->get(route('payroll.employees.show', ['employee' => $jane, 'fy' => 1999]))
            ->assertOk()
            ->assertSee('$1,900.00')
            ->assertDontSee('$3,800.00');

        // A payee with nothing this year opens on the last year they
        // were paid in, not an empty table.
        $departed = $this->employee(['name' => 'Sam Departed', 'status' => Employee::STATUS_INACTIVE]);
        $this->pay($departed, '2026-06-15');

        $this->actingAs($this->admin())
            ->get(route('payroll.employees.show', $departed))
            ->assertOk()
            ->assertSee('$3,800.00');

        // A payee who has never been paid gets the empty states.
        $this->actingAs($this->admin())
            ->get(route('payroll.employees.show', $this->employee(['name' => 'Never Paid'])))
            ->assertOk()
            ->assertSee('Nothing outstanding')
            ->assertSee('No wage payments in this financial year.');
    }

    public function test_a_financial_year_with_no_payments_between_paid_ones_is_offered(): void
    {
        $jane = $this->employee();
        $this->pay($jane, '2024-01-15'); // FY 2023
        $this->pay($jane, '2026-06-15'); // FY 2025 — FY 2024 has no payments

        // Every year from the first pay day to the latest is offered,
        // and an empty one reports itself, not a fallback year.
        $report = $this->reports->employeeReport($this->entity, $jane, 2024);

        $this->assertSame([2026, 2025, 2024, 2023], array_keys($report['years']));
        $this->assertSame(2024, $report['fy']);
        $this->assertSame([], $report['payments']);
        $this->assertEquals(0.0, $report['totals']['gross']);

        $this->actingAs($this->admin())
            ->get(route('payroll.employees.show', ['employee' => $jane, 'fy' => 2024]))
            ->assertOk()
            ->assertSee('No wage payments in this financial year.')
            ->assertDontSee('$3,800.00');
    }

    public function test_the_payee_view_explains_an_over_remittance(): void
    {
        $jane = $this->employee();
        $this->pay($jane, '2026-09-15');
        $this->journal(2210, 320, 900.0);
        $this->journal(5100, 2220, 20.0);

        $this->actingAs($this->admin())
            ->get(route('payroll.employees.show', $jane))
            ->assertOk()
            ->assertSee('The PAYG withholding account is over-remitted by $46.00 — a refund is due from the ATO.')
            ->assertSee('$20.00 of the super payable account balance did not come from payroll accruals')
            ->assertSee('Across all payees the entity still owes $0.00 of PAYG and $456.00 of super.');
    }

    public function test_the_payee_list_and_view_carry_the_owed_figures(): void
    {
        $jane = $this->employee();
        $this->pay($jane, '2026-09-15');

        $this->actingAs($this->admin())
            ->get(route('payroll.employees.index'))
            ->assertOk()
            ->assertSee('Tax & super owed')
            ->assertSee('PAYG $854.00')
            ->assertSee('Super $456.00');

        $this->actingAs($this->admin())
            ->get(route('payroll.employees.show', $jane))
            ->assertOk()
            ->assertSee('Tax and super still owed')
            ->assertSee('PAYG withheld — still to remit')
            ->assertSee('$854.00')
            ->assertSee('$3,800.00');

        // Settled in full, the row reads as owing nothing.
        $this->journal(2210, 320, 854.0);
        $this->journal(2220, 320, 456.0);

        $this->actingAs($this->admin())
            ->get(route('payroll.employees.index'))
            ->assertOk()
            ->assertSee('Tax & super owed')
            ->assertDontSee('PAYG $854.00');
    }

    public function test_the_wage_report_lists_every_payee_for_the_year(): void
    {
        $jane = $this->employee();
        $sam = $this->employee(['name' => 'Sam Departed', 'hourly_rate' => 40, 'status' => Employee::STATUS_INACTIVE]);
        $this->pay($jane, '2026-06-15');
        $this->pay($jane, '2026-09-15');
        $this->pay($sam, '2026-05-15');
        // Remit the PAYG of both older runs: Sam's May $610 and Jane's
        // June $854 — the oldest accruals, so nothing lands on September's.
        $this->journal(2210, 320, 1464.0);

        $report = $this->reports->entityReport($this->entity, null);

        $this->assertSame(2026, $report['fy']);
        $this->assertSame([2026, 2025], array_keys($report['years']));

        // Sam was not paid this year but still owes super, so he stays
        // on the report; Jane's September withholding is all that is
        // left of PAYG.
        $this->assertSame(['Jane Worker', 'Sam Departed'], array_map(fn ($row) => $row['employee']->name, $report['rows']));
        [$janeRow, $samRow] = $report['rows'];
        $this->assertEquals(854.0, $janeRow['owed']['payg']);
        $this->assertEquals(893.0, $janeRow['owed']['super']);
        $this->assertEquals(3800.0, $janeRow['paid']['gross']);
        $this->assertEquals(2946.0, $janeRow['paid']['net']);
        $this->assertEquals(0.0, $samRow['owed']['payg']);
        $this->assertEquals(349.6, $samRow['owed']['super']);
        $this->assertEquals(0.0, $samRow['paid']['gross']);

        $this->assertEquals(854.0, $report['totals']['owed']['payg']);
        $this->assertEquals(1242.6, $report['totals']['owed']['super']);
        $this->assertEquals(3800.0, $report['totals']['paid']['gross']);

        // Last year both were paid: Jane's June $3,800 and Sam's May $3,040.
        $report = $this->reports->entityReport($this->entity, 2025);
        $this->assertSame(['Jane Worker', 'Sam Departed'], array_map(fn ($row) => $row['employee']->name, $report['rows']));
        [$janeRow, $samRow] = $report['rows'];
        $this->assertEquals(3800.0, $janeRow['paid']['gross']);
        $this->assertEquals(3040.0, $samRow['paid']['gross']);
        $this->assertEquals(6840.0, $report['totals']['paid']['gross']);
        $this->assertEquals(5376.0, $report['totals']['paid']['net']);
        $this->assertEquals(786.6, $report['totals']['paid']['super']);

        $this->actingAs($this->admin())
            ->get(route('reports.payroll'))
            ->assertOk()
            ->assertSee('Wage payments')
            ->assertSee('Jane Worker')
            ->assertSee('Sam Departed')
            ->assertSee('$3,800.00')
            ->assertSee('Super to pay')
            ->assertDontSee('$3,040.00')
            ->assertDontSee('$6,840.00');

        $this->actingAs($this->admin())
            ->get(route('reports.payroll', ['fy' => 2025]))
            ->assertOk()
            ->assertSee('$3,040.00')
            ->assertSee('$6,840.00');
    }

    public function test_the_reports_are_payroll_gated(): void
    {
        $jane = $this->employee();

        $this->actingAs($this->staff())
            ->get(route('payroll.employees.show', $jane))
            ->assertForbidden();

        $this->actingAs($this->staff())
            ->get(route('reports.payroll'))
            ->assertForbidden();

        $this->actingAs($this->admin())->get(route('reports.payroll'))->assertOk();

        $this->actingAs(tap(User::factory()->create(['entity_id' => $this->entity->id]))->assignRole('accountant'))
            ->get(route('payroll.employees.show', $jane))
            ->assertOk();

        // The wage report's owed figures are ledger balances: an
        // entity-less user is refused before any IFRS query runs.
        // (The payee list and view carry no 'entity' middleware and
        // lend the entity instead — the test below.)
        $this->actingAs($this->entityLessAdmin())
            ->get(route('reports.payroll'))
            ->assertNotFound();
    }

    public function test_the_payee_list_and_view_lend_an_entity_less_user_the_first_entity(): void
    {
        $jane = $this->employee();
        $this->pay($jane, '2026-09-15');

        // Their routes carry no 'entity' middleware, so IfrsPosting::
        // resolveEntity() lends the entity — the same fallback pay run
        // processing uses — and the figures render against it.
        $this->actingAs($this->entityLessAdmin())
            ->get(route('payroll.employees.index'))
            ->assertOk()
            ->assertSee('Tax & super owed')
            ->assertSee('PAYG $854.00');

        $this->actingAs($this->entityLessAdmin())
            ->get(route('payroll.employees.show', $jane))
            ->assertOk()
            ->assertSee('Tax and super still owed');
    }

    public function test_the_reports_menu_entry_follows_the_gate(): void
    {
        $this->actingAs($this->admin())
            ->get(route('payroll.employees.index'))
            ->assertOk()
            ->assertSee('Wage Payments (Payroll)');

        // Staff open other reports, but not this one.
        $this->actingAs($this->staff())
            ->get('/reports/balance-sheet')
            ->assertOk()
            ->assertDontSee('Wage Payments (Payroll)');
    }
}
