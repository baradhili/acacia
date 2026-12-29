<?php

namespace Modules\Payroll\Tests;

use App\Models\Client;
use App\Models\FiscalPeriod;
use App\Models\Invoice;
use App\Models\User;
use App\Services\IfrsPosting;
use App\Services\OpeningBalances;
use Carbon\Carbon;
use Database\Seeders\IFRSSeeder;
use IFRS\Models\Account;
use IFRS\Models\Entity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Payroll\Models\AdvanceApplication;
use Modules\Payroll\Models\Employee;
use Modules\Payroll\Models\EmployeeAdvance;
use Modules\Payroll\Models\PayRun;
use Modules\Payroll\Observers\UserObserver;
use Modules\Payroll\Services\PayrollService;
use Modules\Payroll\Services\PsiService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Australian payroll: PAYG withholding against the ATO's published
 * NAT 1004 examples, super guarantee (12% from 1 July 2026 — payday
 * super accrues per run), the director and labour-only-contractor
 * rules, and the three-journal posting with reversal. Closely linked
 * payees and PSI workers are flagged through to payslips.
 */
class PayrollTest extends TestCase
{
    use BuildsServiceWork, RefreshDatabase;

    protected Entity $entity;

    protected PayrollService $payroll;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-09-15 09:00'));

        foreach (['admin', 'accountant', 'staff', 'client'] as $role) {
            Role::firstOrCreate(['name' => $role]);
        }

        $this->seed(IFRSSeeder::class);

        $this->entity = IfrsPosting::resolveEntity();
        $this->payroll = app(PayrollService::class);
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

    protected function runWithPayslip(Employee $employee, float $hours = 76): PayRun
    {
        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);

        $this->payroll->addPayslip($run, $employee, $hours);

        return $run->refresh();
    }

    protected function balance(int $code): float
    {
        $account = Account::where('entity_id', $this->entity->id)->where('code', $code)->firstOrFail();

        return OpeningBalances::balanceAt($account, $this->entity, now());
    }

    public function test_withholding_matches_the_ato_schedule_examples(): void
    {
        $jane = $this->employee();

        // NAT 1004 Schedule 1 steps: x = whole dollars of the weekly
        // equivalent + 99 cents (weekly $2,000 → x 2,000.99 → y 458.58
        // → 459; fortnightly $3,100 → x 1,550.99 → 314.58 → 315 → 630;
        // monthly $8,666.67 → ×3÷13 = 2,000.00 → x 2,000.99 → 459 →
        // ×13÷3 rounded to the nearest dollar = 1,989). The x
        // construction was added after an STP-certified app
        // cross-check caught the raw-equivalent version under-
        // withholding (see the quarterly test).
        $this->assertSame(459.0, $this->payroll->withholding($jane, 2000, 'weekly'));
        $this->assertSame(138.0, $this->payroll->withholding($jane, 1000, 'weekly'));
        $this->assertSame(630.0, $this->payroll->withholding($jane, 3100, 'fortnightly'));
        $this->assertSame(166.0, $this->payroll->withholding($jane, 1600, 'fortnightly'));
        $this->assertSame(1989.0, $this->payroll->withholding($jane, 8666.67, 'monthly'));

        // Below the threshold band: nothing withheld.
        $this->assertSame(0.0, $this->payroll->withholding($jane, 300, 'weekly'));
    }

    public function test_withholding_uses_scale_1_without_the_tax_free_threshold(): void
    {
        $jane = $this->employee(['tax_free_threshold' => false]);

        // x = 1,000.99 → 0.36x − 95.5254 = 264.83 → 265.
        $this->assertSame(265.0, $this->payroll->withholding($jane, 1000, 'weekly'));
    }

    public function test_no_tfn_withholds_47_percent(): void
    {
        $jane = $this->employee(['tfn' => null]);

        $this->assertSame(470.0, $this->payroll->withholding($jane, 1000, 'weekly'));
    }

    public function test_contractors_withhold_nothing_and_labour_only_contractors_still_earn_super(): void
    {
        $companyContractor = $this->employee([
            'employment_type' => Employee::TYPE_CONTRACTOR,
            'labour_only' => false,
        ]);
        $labourOnly = $this->employee([
            'employment_type' => Employee::TYPE_CONTRACTOR,
            'labour_only' => true,
        ]);

        $this->assertSame(0.0, $this->payroll->withholding($companyContractor, 2000, 'weekly'));
        $this->assertSame(0.0, $this->payroll->superContribution($companyContractor, 2000, now()));

        $this->assertSame(0.0, $this->payroll->withholding($labourOnly, 2000, 'weekly'));
        $this->assertSame(240.0, $this->payroll->superContribution($labourOnly, 2000, now()));
    }

    public function test_director_fees_withhold_and_earn_super(): void
    {
        // The spec's worked example: $5,000 monthly director fee → $600 SG.
        $director = $this->employee([
            'employment_type' => Employee::TYPE_DIRECTOR,
            'payment_basis' => Employee::BASIS_SALARY,
            'annual_salary' => 60000,
        ]);

        $run = $this->payroll->createRun([
            'frequency' => 'monthly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'payment_date' => '2026-09-30',
        ]);
        $this->payroll->addPayslip($run, $director);

        $payslip = $run->payslips()->first();
        $this->assertEquals(5000.0, (float) $payslip->gross);
        $this->assertEquals(600.0, (float) $payslip->super);
        $this->assertGreaterThan(0, (float) $payslip->payg_withheld);
        $this->assertEquals(round(5000 - (float) $payslip->payg_withheld, 2), (float) $payslip->net_pay);
    }

    public function test_quarterly_withholding_spreads_the_lump_across_its_thirteen_weeks(): void
    {
        $jane = $this->employee();

        // NAT 1004's quarterly steps: ÷ 13, ignore cents, add 99
        // cents, scale 2 on that x, × 13. $26,000 → x 2,000.99 → 459
        // → $5,967; $13,000 → x 1,000.99 → 138 → $1,794; $4,680 →
        // x 360.99 sits below the tax-free band → nothing withheld.
        $this->assertSame(5967.0, $this->payroll->withholding($jane, 26000, 'quarterly'));
        $this->assertSame(1794.0, $this->payroll->withholding($jane, 13000, 'quarterly'));
        $this->assertSame(0.0, $this->payroll->withholding($jane, 4680, 'quarterly'));

        // The case that caught the missing x construction: an
        // STP-certified app withholds $7,852 on the same earnings —
        // raw-equivalent maths gave $7,839 (y 603 vs 604; the 99c
        // pushes x from 2,453.33 to 2,453.99 and y over the rounding
        // boundary).
        $this->assertSame(7852.0, $this->payroll->withholding($jane, 31893.34, 'quarterly'));
    }

    public function test_a_quarterly_director_run_apportions_salary_and_withholds_quarterly(): void
    {
        $director = $this->employee([
            'employment_type' => Employee::TYPE_DIRECTOR,
            'payment_basis' => Employee::BASIS_SALARY,
            'annual_salary' => 60000,
        ]);

        $run = $this->payroll->createRun([
            'frequency' => 'quarterly',
            'period_start' => '2026-07-01',
            'period_end' => '2026-09-30',
            'payment_date' => '2026-09-30',
        ]);

        // Salary staff are seeded on run creation: a quarter of the
        // annual salary, withholding spread across the 13 weeks the
        // quarter covers ($15,000 ÷ 13 → $187/week → × 13), and SG at
        // the 12% rate in force from 1 July 2026.
        $payslip = $run->payslips()->first();
        $this->assertEquals(15000.0, (float) $payslip->gross);
        $this->assertEquals(2431.0, (float) $payslip->payg_withheld);
        $this->assertEquals(1800.0, (float) $payslip->super);
        $this->assertEquals(12569.0, (float) $payslip->net_pay);

        $this->actingAs($this->admin())
            ->get(route('payroll.runs.create'))
            ->assertOk()
            ->assertSee('Quarterly');
    }

    public function test_a_quarterly_run_seeds_a_psi_residual_director_with_the_attribution_remainder(): void
    {
        // Failing the Results Test locks PSI mode on — the gate the
        // residual computation requires.
        app(PsiService::class)->recordResultsTest($this->entity, [
            'specific_result' => true, 'own_equipment' => true, 'liable_for_defects' => false,
        ]);

        $this->serviceInvoice(Client::factory()->create(['name' => 'Main Client']), 8500);
        $this->serviceInvoice(Client::factory()->create(['name' => 'Other Client']), 1500);

        $director = $this->employee([
            'employment_type' => Employee::TYPE_DIRECTOR,
            'payment_basis' => Employee::BASIS_PSI_RESIDUAL,
            'is_personal_services' => true,
        ]);

        $q1 = $this->payroll->createRun([
            'frequency' => 'quarterly',
            'period_start' => '2026-07-01',
            'period_end' => '2026-09-30',
            'payment_date' => '2026-09-30',
        ]);

        // The FY's whole service income is still unattributed, so the
        // director's seeded gross is the full remainder — withholding
        // spread across the quarter's 13 weeks ($10,000 ÷ 13 →
        // $77/week → × 13) and SG at the 12% rate in force.
        $payslip = $q1->payslips()->first();
        $this->assertEquals(10000.0, (float) $payslip->gross);
        $this->assertEquals(1001.0, (float) $payslip->payg_withheld);
        $this->assertEquals(1200.0, (float) $payslip->super);
        $this->assertEquals(8999.0, (float) $payslip->net_pay);

        // Processing pays the wages, so the attribution nets to zero —
        // and the next quarterly run with no new income seeds nothing.
        $this->payroll->process($q1);
        $this->assertSame(0.0, app(PsiService::class)->attribution($this->entity)['net_psi']);

        $q2 = $this->payroll->createRun([
            'frequency' => 'quarterly',
            'period_start' => '2026-10-01',
            'period_end' => '2026-12-31',
            'payment_date' => '2026-12-31',
        ]);
        $this->assertSame(0, $q2->payslips()->count());

        // New service income in Q2 re-opens the remainder by exactly
        // that amount for the next quarterly run.
        $this->serviceInvoice(Client::factory()->create(['name' => 'Q2 Client']), 6000, '2026-11-10');

        $q3 = $this->payroll->createRun([
            'frequency' => 'quarterly',
            'period_start' => '2026-10-01',
            'period_end' => '2026-12-31',
            'payment_date' => '2026-12-31',
        ]);
        $this->assertEquals(6000.0, (float) $q3->payslips()->first()->gross);

        // A concurrent second draft must not double-seed: q3's
        // unprocessed residual payslip reserves the remainder for
        // its financial year.
        $shadow = $this->payroll->createRun([
            'frequency' => 'quarterly',
            'period_start' => '2026-10-01',
            'period_end' => '2026-12-31',
            'payment_date' => '2026-12-31',
        ]);
        $this->assertSame(0, $shadow->payslips()->count());
    }

    public function test_processing_refuses_a_stale_psi_residual_payslip(): void
    {
        app(PsiService::class)->recordResultsTest($this->entity, ['liable_for_defects' => false]);

        $invoice = $this->serviceInvoice(Client::factory()->create(['name' => 'Stale Client']), 6000, '2026-11-10');

        $director = $this->employee([
            'employment_type' => Employee::TYPE_DIRECTOR,
            'payment_basis' => Employee::BASIS_PSI_RESIDUAL,
            'is_personal_services' => true,
        ]);

        $run = $this->payroll->createRun([
            'frequency' => 'quarterly',
            'period_start' => '2026-10-01',
            'period_end' => '2026-12-31',
            'payment_date' => '2026-12-31',
        ]);
        $this->assertEquals(6000.0, (float) $run->payslips()->first()->gross);

        // The invoice is cancelled after seeding: the requirement
        // shrinks below the seeded gross, and posting must refuse.
        $invoice->update(['status' => Invoice::STATUS_CANCELLED]);

        try {
            $this->payroll->process($run);
            $this->fail('Processing a stale PSI-residual payslip should refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('exceed the remaining PSI requirement', $e->getMessage());
        }

        $this->assertFalse($run->refresh()->isProcessed());
        $this->assertEquals(0.0, $this->balance(5100));
    }

    public function test_psi_residual_payslips_respect_the_gates(): void
    {
        $director = $this->employee([
            'employment_type' => Employee::TYPE_DIRECTOR,
            'payment_basis' => Employee::BASIS_PSI_RESIDUAL,
            'is_personal_services' => true,
        ]);

        $quarterly = [
            'frequency' => 'quarterly',
            'period_start' => '2026-07-01',
            'period_end' => '2026-09-30',
            'payment_date' => '2026-09-30',
        ];

        // PSI mode never recorded: seeding skips, a computed payslip
        // refuses — but an explicit gross still pays.
        $run = $this->payroll->createRun($quarterly);
        $this->assertSame(0, $run->payslips()->count());

        try {
            $this->payroll->addPayslip($run, $director);
            $this->fail('A psi_residual payslip without PSI mode should refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('PSI mode is off', $e->getMessage());
        }

        $this->payroll->addPayslip($run, $director, null, 5000.0);
        $this->assertEquals(5000.0, (float) $run->payslips()->first()->gross);

        // PSI mode on, but the run is monthly: computed refuses.
        app(PsiService::class)->recordResultsTest($this->entity, ['liable_for_defects' => false]);

        $monthly = $this->payroll->createRun([
            'frequency' => 'monthly',
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'payment_date' => '2026-10-31',
        ]);

        try {
            $this->payroll->addPayslip($monthly, $director);
            $this->fail('A psi_residual payslip off a quarterly run should refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('quarterly runs', $e->getMessage());
        }

        // A second active psi_residual payee: the remainder is
        // entity-wide, so neither is seeded and computing refuses.
        $this->employee([
            'name' => 'Second Director',
            'employment_type' => Employee::TYPE_DIRECTOR,
            'payment_basis' => Employee::BASIS_PSI_RESIDUAL,
            'is_personal_services' => true,
        ]);

        $crowded = $this->payroll->createRun($quarterly);
        $this->assertSame(0, $crowded->payslips()->count());

        try {
            $this->payroll->addPayslip($crowded, $director);
            $this->fail('A psi_residual payslip with two active residual payees should refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('More than one PSI-residual payee', $e->getMessage());
        }
    }

    public function test_super_guarantee_rate_follows_the_pay_date(): void
    {
        $jane = $this->employee();

        $this->assertSame(0.12, $this->payroll->sgRate(Carbon::parse('2026-09-15')));
        $this->assertSame(0.115, $this->payroll->sgRate(Carbon::parse('2026-06-30')));
    }

    public function test_processing_a_run_posts_the_three_journals(): void
    {
        $jane = $this->employee(); // 76h × $50 = $3,800 gross, PAYG $854, super $456
        $run = $this->runWithPayslip($jane);

        $this->payroll->process($run);

        $payslip = $run->payslips()->first();
        $this->assertEquals(3800.0, (float) $payslip->gross);
        $this->assertEquals(854.0, (float) $payslip->payg_withheld);
        $this->assertEquals(456.0, (float) $payslip->super);
        $this->assertEquals(2946.0, (float) $payslip->net_pay);

        // Dr expenses, Cr liabilities and the bank; the wages-payable
        // accrual nets to zero once the net is paid.
        $this->assertEquals(3800.0, $this->balance(5100));
        $this->assertEquals(456.0, $this->balance(5150));
        $this->assertEquals(-854.0, $this->balance(2210));
        $this->assertEquals(-456.0, $this->balance(2220));
        $this->assertEquals(0.0, $this->balance(2235));
        $this->assertEquals(-2946.0, $this->balance(320));

        $this->assertTrue($run->refresh()->isProcessed());
        $this->assertNotNull($run->ifrs_transaction_id);
    }

    public function test_a_deduction_reduces_net_pay_and_clears_the_advance(): void
    {
        // Jane's personal card spend landed on the business account:
        // an $11.50 advance she owes back. The next run deducts it
        // post-tax — gross, PAYG and super untouched — so the bank
        // moves $11.50 less and Employee Advances clears.
        $jane = $this->employee();
        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $jane->id,
            'amount' => 11.50,
            'description' => 'Personal card spend',
        ]);

        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);
        $this->payroll->addPayslip($run, $jane, 76, null, 11.50);

        $payslip = $run->payslips()->first();
        $this->assertEquals(3800.0, (float) $payslip->gross);
        $this->assertEquals(854.0, (float) $payslip->payg_withheld);
        $this->assertEquals(11.50, (float) $payslip->deduction);
        $this->assertEquals(2934.50, (float) $payslip->net_pay);

        $this->payroll->process($run);

        // The accrual credits Employee Advances with the deduction;
        // the advance against it came in via the reconciliation screen
        // in the real flow, so 470 shows the recovery leg alone here.
        $this->assertEquals(3800.0, $this->balance(5100));
        $this->assertEquals(456.0, $this->balance(5150));
        $this->assertEquals(-854.0, $this->balance(2210));
        $this->assertEquals(0.0, $this->balance(2235));
        $this->assertEquals(-11.50, $this->balance(470));
        $this->assertEquals(-2934.50, $this->balance(320));

        $advance = EmployeeAdvance::firstOrFail();
        $this->assertFalse($advance->isOutstanding());
        $this->assertEquals(11.50, (float) $advance->recovered_amount);
    }

    public function test_a_deduction_above_net_pay_refuses_and_posts_nothing(): void
    {
        $jane = $this->employee();
        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);

        try {
            $this->payroll->addPayslip($run, $jane, 76, null, 2946.01);
            $this->fail('A deduction above net pay must refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('exceeds net pay', $e->getMessage());
        }

        $this->assertCount(0, $run->payslips()->get());
    }

    public function test_a_partial_deduction_recovers_across_runs_and_reversing_gives_it_back(): void
    {
        // A $50 advance recovered $11.50 at a time: each run applies
        // its deduction to the running recovered_amount, and reversing
        // a run gives exactly that run's applications back —
        // outstanding stays truthful throughout.
        $jane = $this->employee();
        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $jane->id,
            'amount' => 50.00,
            'description' => 'Personal card spend',
        ]);

        $first = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);
        $this->payroll->addPayslip($first, $jane, 76, null, 11.50);
        $this->payroll->process($first);

        $advance = EmployeeAdvance::firstOrFail();
        $this->assertTrue($advance->isOutstanding());
        $this->assertEquals(38.50, $advance->outstandingAmount());
        $this->assertSame(1, AdvanceApplication::count());
        $this->assertEquals(11.50, (float) AdvanceApplication::first()->amount);

        $second = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-15',
            'period_end' => '2026-09-28',
            'payment_date' => '2026-09-29',
        ]);
        $this->payroll->addPayslip($second, $jane, 76, null, 38.50);
        $this->payroll->process($second);

        $this->assertFalse($advance->refresh()->isOutstanding());

        $this->payroll->reverse($second);

        $this->assertTrue($advance->refresh()->isOutstanding());
        $this->assertEquals(38.50, $advance->outstandingAmount());
        $this->assertSame(1, AdvanceApplication::count());
    }

    public function test_reversing_releases_only_what_the_run_actually_allocated(): void
    {
        // A hand-typed deduction with no advance behind it, then a
        // later run recovering the real advance: reversing the first
        // must not strip the second's recovery — the release is the
        // recorded applications, never the payslip's whole deduction.
        $jane = $this->employee();
        $first = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);
        $this->payroll->addPayslip($first, $jane, 76, null, 100.00);
        $this->payroll->process($first);

        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $jane->id,
            'amount' => 100.00,
            'description' => 'Personal card spend',
        ]);

        $second = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-15',
            'period_end' => '2026-09-28',
            'payment_date' => '2026-09-29',
        ]);
        $this->payroll->addPayslip($second, $jane, 76, null, 100.00);
        $this->payroll->process($second);

        $advance = EmployeeAdvance::firstOrFail();
        $this->assertFalse($advance->isOutstanding());
        $this->assertSame(1, AdvanceApplication::count());

        $this->payroll->reverse($first);

        // The first run allocated nothing — the second's recovery
        // survives it whole.
        $this->assertFalse($advance->refresh()->isOutstanding());
        $this->assertSame(1, AdvanceApplication::count());

        $this->payroll->reverse($second);

        $this->assertTrue($advance->refresh()->isOutstanding());
        $this->assertSame(0, AdvanceApplication::count());
    }

    public function test_a_deduction_absorbing_the_whole_net_posts_no_payment_journal(): void
    {
        // The deduction takes the entire net: nothing leaves the
        // bank, so no payment journal exists to post (a zero-leg
        // journal cannot), and the run carries a null payment
        // transaction id.
        $jane = $this->employee();
        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $jane->id,
            'amount' => 2946.00,
            'description' => 'Personal card spend',
        ]);

        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);
        $this->payroll->addPayslip($run, $jane, 76, null, 2946.00);

        $this->payroll->process($run);

        $this->assertEquals(0.0, (float) $run->payslips()->first()->net_pay);
        $this->assertNull($run->ifrs_payment_transaction_id);
        $this->assertEquals(3800.0, $this->balance(5100));
        $this->assertEquals(-854.0, $this->balance(2210));
        $this->assertEquals(0.0, $this->balance(2235));
        $this->assertEquals(-2946.0, $this->balance(470));
        $this->assertEquals(0.0, $this->balance(320));

        // And the reversal mirrors what was posted.
        $this->payroll->reverse($run);
        foreach ([5100, 2210, 470, 320] as $code) {
            $this->assertEquals(0.0, $this->balance($code));
        }
    }

    public function test_an_employee_with_an_advance_refuses_deletion(): void
    {
        // The advance is a live debt the books carry — deleting the
        // payee would retire it silently (the FK restricts; this is
        // the message the restriction deserves).
        $jane = $this->employee();
        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $jane->id,
            'amount' => 11.50,
            'description' => 'Personal card spend',
        ]);

        $this->actingAs($this->admin())
            ->delete(route('payroll.employees.destroy', $jane))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertNotNull($jane->fresh());
    }

    public function test_recovery_credits_the_advances_own_account_not_the_configured_one(): void
    {
        // The advance pinned the receivable it posted to; a later
        // config change (or a hand-migrated chart) must not strand
        // it: the recovery credits the stored account, and the
        // currently configured one is not touched.
        $jane = $this->employee();
        $legacy = Account::create([
            'name' => 'Legacy Advances',
            'account_type' => Account::RECEIVABLE,
            'code' => 475,
            'currency_id' => $this->entity->currency_id,
            'entity_id' => $this->entity->id,
        ]);
        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $jane->id,
            'amount' => 11.50,
            'description' => 'Personal card spend',
            'ifrs_account_id' => $legacy->id,
        ]);

        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);
        $this->payroll->addPayslip($run, $jane, 76, null, 11.50);
        $this->payroll->process($run);

        $this->assertEquals(-11.50, $this->balance(475));
        $this->assertEquals(0.0, $this->balance(470));
        $this->assertFalse(EmployeeAdvance::firstOrFail()->refresh()->isOutstanding());
    }

    public function test_a_stale_reversal_target_refuses(): void
    {
        // The reverse decision was made about a processing instance;
        // when the run was reprocessed since (the expected processed_at
        // no longer matches), the reversal refuses instead of undoing
        // journals the decision never saw.
        $jane = $this->employee();
        $run = $this->runWithPayslip($jane);
        $this->payroll->process($run);

        try {
            $this->payroll->reverse($run, 999999);
            $this->fail('A stale reversal target must refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(__('payroll.runs.error_stale_cycle'), $e->getMessage());
        }

        $this->assertTrue($run->refresh()->isProcessed());

        // The current cycle's own accrual id reverses fine.
        $this->payroll->reverse($run, (int) $run->ifrs_transaction_id);
        $this->assertFalse($run->refresh()->isProcessed());
    }

    public function test_outstanding_advances_flow_onto_the_payslip_automatically(): void
    {
        // No manual intervention: the advance recorded from the bank
        // feed lands on the run's seeded payslip as its deduction,
        // capped at net pay, and processing recovers it.
        $salary = $this->employee([
            'payment_basis' => Employee::BASIS_SALARY,
            'annual_salary' => 80000,
        ]);
        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $salary->id,
            'amount' => 11.50,
            'description' => 'Personal card spend',
        ]);

        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);

        $payslip = $run->payslips()->where('employee_id', $salary->id)->firstOrFail();
        $this->assertEquals(11.50, (float) $payslip->deduction);
        $this->assertEquals(
            round((float) $payslip->gross - (float) $payslip->payg_withheld - 11.50, 2),
            (float) $payslip->net_pay
        );

        $this->payroll->process($run);

        $this->assertFalse(EmployeeAdvance::firstOrFail()->refresh()->isOutstanding());
    }

    public function test_an_auto_deduction_caps_at_net_pay(): void
    {
        // A debt larger than the run's net recovers what fits; the
        // rest waits for the next run — never a negative payout.
        $salary = $this->employee([
            'payment_basis' => Employee::BASIS_SALARY,
            'annual_salary' => 80000,
        ]);
        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $salary->id,
            'amount' => 100000.00,
            'description' => 'Far too much',
        ]);

        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);

        $payslip = $run->payslips()->where('employee_id', $salary->id)->firstOrFail();
        $net = round((float) $payslip->gross - (float) $payslip->payg_withheld, 2);
        $this->assertEquals($net, (float) $payslip->deduction);
        $this->assertEquals(0.0, (float) $payslip->net_pay);

        // Processing lands the capped recovery: the deduction pays
        // back exactly the net-pay cap, the payslip still pays out
        // zero, and only that slice of the debt is gone.
        $this->payroll->process($run);

        $payslip->refresh();
        $advance = EmployeeAdvance::firstOrFail()->refresh();
        $this->assertEquals($net, (float) $payslip->deduction);
        $this->assertEquals(0.0, (float) $payslip->net_pay);
        $this->assertEquals($net, (float) $advance->recovered_amount);
        $this->assertEquals(round(100000.00 - $net, 2), round($advance->outstandingAmount(), 2));
        $this->assertTrue($advance->isOutstanding());
    }

    public function test_an_explicit_deduction_overrides_or_postpones_the_auto_default(): void
    {
        // 0 is the deliberate postponement (the debt waits); any other
        // amount is used exactly as given, never silently adjusted.
        $jane = $this->employee();
        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $jane->id,
            'amount' => 11.50,
            'description' => 'Personal card spend',
        ]);

        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);

        // Jane is hourly without hours — add her payslip explicitly.
        $postponed = $this->payroll->addPayslip($run, $jane, 76, null, 0.0);
        $this->assertEquals(0.0, (float) $postponed->deduction);
        $this->assertEquals(2946.0, (float) $postponed->net_pay);

        $partial = $this->payroll->addPayslip($run, $jane, 76, null, 5.00);
        $this->assertEquals(5.00, (float) $partial->deduction);
        $this->assertEquals(2941.0, (float) $partial->net_pay);

        // Unspecified takes the outstanding debt.
        $automatic = $this->payroll->addPayslip($run, $jane, 76);
        $this->assertEquals(11.50, (float) $automatic->deduction);
    }

    public function test_a_deduction_only_resubmit_keeps_the_stored_hours_and_notes(): void
    {
        // The screen promises "resubmit to update" — a resubmit that
        // carries only the deduction must not drop the hours an
        // hourly payslip was built on (no hours means no gross to
        // compute) or the notes already stored.
        $jane = $this->employee();
        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $jane->id,
            'amount' => 11.50,
            'description' => 'Personal card spend',
        ]);
        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);

        $this->payroll->addPayslip($run, $jane, 76, null, 5.00, 'Half the fortnight');

        $resubmitted = $this->payroll->addPayslip($run, $jane, null, null, 11.50);

        $this->assertEquals(76, (float) $resubmitted->hours);
        $this->assertEquals('Half the fortnight', $resubmitted->notes);
        $this->assertEquals(11.50, (float) $resubmitted->deduction);
        $this->assertEquals(2934.50, (float) $resubmitted->net_pay);
    }

    public function test_a_deduction_only_resubmit_keeps_a_stored_gross_override(): void
    {
        // A blank gross field on a resubmit must not silently revert
        // an overridden gross to the salary default — that changes
        // what the run pays. The override is stored on the payslip so
        // the resubmit keeps paying the overridden figure.
        $salary = $this->employee([
            'payment_basis' => Employee::BASIS_SALARY,
            'annual_salary' => 78000,
        ]);
        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $salary->id,
            'amount' => 11.50,
            'description' => 'Personal card spend',
        ]);
        $run = $this->payroll->createRun([
            'frequency' => 'monthly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'payment_date' => '2026-09-30',
        ]);

        // Seeded at the 6500 monthly default; override down to 2000.
        $overridden = $this->payroll->addPayslip($run, $salary, null, 2000.00);
        $this->assertEquals(2000.00, (float) $overridden->gross);

        $resubmitted = $this->payroll->addPayslip($run, $salary, null, null, 11.50);

        $this->assertEquals(2000.00, (float) $resubmitted->gross);
        $this->assertEquals(2000.00, (float) $resubmitted->gross_override);
        $this->assertEquals(11.50, (float) $resubmitted->deduction);
    }

    public function test_an_advance_recorded_after_the_payslip_still_lands_at_processing(): void
    {
        // The payslip was built while nothing was owed; the advance
        // was recorded from the bank feed afterwards. Processing
        // re-derives the auto deduction under its locks, so the debt
        // flows onto the run without anyone resubmitting the payslip.
        $salary = $this->employee([
            'payment_basis' => Employee::BASIS_SALARY,
            'annual_salary' => 80000,
        ]);
        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);

        $payslip = $run->payslips()->where('employee_id', $salary->id)->firstOrFail();
        $this->assertEquals(0.0, (float) $payslip->deduction);
        $this->assertTrue((bool) $payslip->deduction_auto);

        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $salary->id,
            'amount' => 11.50,
            'description' => 'Personal card spend',
        ]);

        $this->payroll->process($run);

        $payslip = $payslip->refresh();
        $this->assertEquals(11.50, (float) $payslip->deduction);
        $this->assertEquals(
            round((float) $payslip->gross - (float) $payslip->payg_withheld - 11.50, 2),
            (float) $payslip->net_pay
        );
        $this->assertFalse(EmployeeAdvance::firstOrFail()->refresh()->isOutstanding());
    }

    public function test_an_explicit_zero_deduction_postpones_even_at_processing(): void
    {
        // 0 is the deliberate postponement: it is never adjusted by
        // the processing-time revalidation, so the debt waits for a
        // later run even though it is outstanding when this one
        // processes.
        $jane = $this->employee();
        $run = $this->payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-14',
            'payment_date' => '2026-09-15',
        ]);
        $payslip = $this->payroll->addPayslip($run, $jane, 76, null, 0.0);

        EmployeeAdvance::create([
            'entity_id' => $this->entity->id,
            'employee_id' => $jane->id,
            'amount' => 11.50,
            'description' => 'Personal card spend',
        ]);

        $this->payroll->process($run);

        $this->assertEquals(0.0, (float) $payslip->refresh()->deduction);
        $this->assertTrue(EmployeeAdvance::firstOrFail()->refresh()->isOutstanding());
    }

    public function test_reversing_a_run_restores_the_balances(): void
    {
        $jane = $this->employee();
        $run = $this->runWithPayslip($jane);
        $this->payroll->process($run);

        $this->payroll->reverse($run);

        $this->assertFalse($run->refresh()->isProcessed());
        $this->assertEquals(0.0, $this->balance(5100));
        $this->assertEquals(0.0, $this->balance(5150));
        $this->assertEquals(0.0, $this->balance(2210));
        $this->assertEquals(0.0, $this->balance(2220));
        $this->assertEquals(0.0, $this->balance(320));
    }

    public function test_a_locked_payment_date_refuses_to_process(): void
    {
        $jane = $this->employee();
        $run = $this->runWithPayslip($jane);

        FiscalPeriod::create([
            'name' => 'Locked month',
            'year' => 2026,
            'period_type' => FiscalPeriod::TYPE_MONTHLY,
            'start_date' => Carbon::parse('2026-09-01')->startOfMonth(),
            'end_date' => Carbon::parse('2026-09-30')->endOfMonth(),
            'is_locked' => true,
            'locked_at' => now(),
        ]);

        try {
            $this->payroll->process($run);
            $this->fail('Processing into a locked period should refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('locked period', $e->getMessage());
        }

        $this->assertFalse($run->refresh()->isProcessed());
        $this->assertEquals(0.0, $this->balance(5100));
    }

    public function test_payslips_snapshot_and_display_the_closely_linked_and_psi_flags(): void
    {
        $spouse = $this->employee([
            'name' => 'Sam Associate',
            'is_closely_linked' => true,
            'is_personal_services' => true,
        ]);
        $run = $this->runWithPayslip($spouse);

        $this->actingAs($this->admin())
            ->get(route('payroll.runs.show', $run))
            ->assertOk()
            ->assertSee('Sam Associate')
            ->assertSee('closely linked')
            ->assertSee('PSI');
    }

    public function test_the_payroll_screens_are_gated(): void
    {
        $staff = tap(User::factory()->create(['entity_id' => $this->entity->id]))->assignRole('staff');

        $this->actingAs($staff)->get('/payroll')->assertForbidden();
        $this->actingAs($this->admin())->get('/payroll')->assertOk()->assertSee('New pay run');
    }

    public function test_editing_a_payee_loads_their_record(): void
    {
        $jane = $this->employee();

        // If implicit binding skips (controller variable not matching
        // the route parameter), edit renders the blank "Add staff member"
        // form instead of Jane's record.
        $this->actingAs($this->admin())
            ->get(route('payroll.employees.edit', $jane))
            ->assertOk()
            ->assertSee('Edit staff member')
            ->assertSee($jane->name)
            ->assertSee('value="'.$jane->tfn.'"', false)
            // the form must spoof PUT: a bare POST hits a PUT-only
            // route and dies with MethodNotAllowedHttpException
            ->assertSee('name="_method" value="PUT"', false);

        // the create form must NOT spoof — that would turn the store
        // POST into a PUT and 405 it instead
        $this->actingAs($this->admin())
            ->get(route('payroll.employees.create'))
            ->assertOk()
            ->assertDontSee('name="_method"');

        // submit the way the browser does: a POST body carrying
        // _method=PUT — exercises the spoofing the form relies on
        $admin = $this->admin(); // resolve before counting: each call makes a fresh user/payee
        $countBefore = Employee::count();
        $this->actingAs($admin)
            ->post(route('payroll.employees.update', $jane), [
                '_method' => 'PUT',
                'name' => 'Jane Renamed',
                'employment_type' => Employee::TYPE_EMPLOYEE,
                'payment_basis' => Employee::BASIS_HOURLY,
                'hourly_rate' => 55,
                'status' => 'active',
            ])
            ->assertRedirect(route('payroll.employees.index'));

        // the update must change Jane, not duplicate her (the count is
        // relative — user creation now seeds linked payees)
        $this->assertSame($countBefore, Employee::count());
        $this->assertSame('Jane Renamed', $jane->fresh()->name);
    }

    public function test_every_staff_user_is_seeded_a_linked_payee(): void
    {
        $admin = $this->admin();

        $payee = Employee::where('user_id', $admin->id)->first();
        $this->assertNotNull($payee);
        $this->assertSame($admin->name, $payee->name);
        $this->assertSame($admin->email, $payee->email);
        $this->assertSame($this->entity->id, $payee->entity_id);

        // portal clients are customers, not payees — but the check
        // only bites when the role is held at seeding time (roles are
        // usually assigned after creation; the client role itself is
        // slated for removal)
        $client = tap(User::withoutEvents(
            fn () => User::factory()->create(['entity_id' => $this->entity->id])
        ))->assignRole('client');

        $this->assertNull(UserObserver::ensureEmployeeFor($client));
        $this->assertNull(Employee::where('user_id', $client->id)->first());
    }

    public function test_the_sync_command_backfills_missing_payees(): void
    {
        $admin = $this->admin();
        // a user whose payee predates the observer (or was removed)
        Employee::where('user_id', $admin->id)->delete();
        $this->assertNull(Employee::where('user_id', $admin->id)->first());

        $this->artisan('payroll:sync-users')
            ->expectsOutputToContain("Created staff record for {$admin->name}")
            ->assertSuccessful();

        $payee = Employee::where('user_id', $admin->id)->first();
        $this->assertNotNull($payee);
        $this->assertSame($admin->name, $payee->name);

        // idempotent: nothing new on a second run
        $this->artisan('payroll:sync-users')->assertSuccessful();
        $this->assertSame(1, Employee::where('user_id', $admin->id)->count());
    }
}
