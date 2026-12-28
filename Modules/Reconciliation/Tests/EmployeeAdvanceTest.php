<?php

namespace Modules\Reconciliation\Tests;

use App\Models\FiscalPeriod;
use App\Models\User;
use App\Services\OpeningBalances;
use Carbon\Carbon;
use IFRS\Models\Account;
use IFRS\Models\Currency;
use IFRS\Models\Entity;
use IFRS\Models\Ledger;
use IFRS\Models\ReportingPeriod;
use IFRS\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\Payroll\Models\Employee;
use Modules\Payroll\Models\EmployeeAdvance;
use Modules\Payroll\Services\PayrollService;
use Modules\Reconciliation\Models\BankTransaction;
use Modules\Reconciliation\Models\ReconciliationHistory;
use Modules\Reconciliation\Services\BankChargeService;
use Modules\Reconciliation\Services\BankTransferService;
use Modules\Reconciliation\Services\EmployeeAdvanceService;
use Modules\Reconciliation\Services\ReconciliationService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Employee advances from the bank feed: a personal spend that landed
 * on the business account (money-out) posts Dr Employee Advances /
 * Cr bank, dated the line's date, matched to the journal's bank leg —
 * and becomes a tracked debt the pay run recovers through a payslip
 * deduction, crediting the account back and applying the advance.
 * The whole loop is exercised here: bank line → advance → pay run →
 * recovered, and back on reversal.
 */
class EmployeeAdvanceTest extends TestCase
{
    use RefreshDatabase;

    protected Entity $entity;

    protected Account $operating;

    protected EmployeeAdvanceService $service;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-06 09:00'));

        $this->entity = $this->seedIfrs();
        $this->operating = $this->account(320);
        $this->service = app(EmployeeAdvanceService::class);
        // The advance card and its route are admin/accountant-gated
        // (Payroll's employee data); the suite acts as an accountant.
        Role::firstOrCreate(['name' => 'accountant']);
        $this->user = tap(User::factory()->create(['entity_id' => $this->entity->id]))->assignRole('accountant');
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    /**
     * The minimum chart for the full loop: the bank, the payroll
     * accounts PayrollService::process() resolves (the lazy
     * accountOrCreate ones — super expense, wages payable, advances —
     * create themselves), mirrors the payroll suites' fixtures.
     */
    protected function seedIfrs(): Entity
    {
        $entity = Entity::create([
            'name' => 'Test Entity',
            'locale' => 'en_AU',
            'multi_currency' => false,
            'year_start' => 7,
        ]);

        $currency = Currency::create([
            'name' => 'Australian Dollar',
            'currency_code' => 'AUD',
            'entity_id' => $entity->id,
        ]);
        $entity->update(['currency_id' => $currency->id]);
        $entity->refresh();

        ReportingPeriod::create([
            'period_count' => 1,
            'calendar_year' => 2026,
            'status' => ReportingPeriod::OPEN,
            'entity_id' => $entity->id,
        ]);

        $accountData = [
            ['Operating Account', Account::BANK, 320],
            ['Salaries & Wages', Account::OPERATING_EXPENSE, 5100],
            ['PAYG Withholding Payable', Account::CURRENT_LIABILITY, 2210],
            ['Superannuation Payable', Account::CURRENT_LIABILITY, 2220],
        ];
        foreach ($accountData as [$name, $type, $code]) {
            Account::create([
                'name' => $name,
                'account_type' => $type,
                'code' => $code,
                'currency_id' => $currency->id,
                'entity_id' => $entity->id,
            ]);
        }

        return $entity;
    }

    protected function account(int $code): Account
    {
        return Account::where('entity_id', $this->entity->id)->where('code', $code)->firstOrFail();
    }

    protected function balance(int $code): float
    {
        $account = $this->account($code);

        return OpeningBalances::balanceAt($account, $this->entity, now());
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

    protected function personalSpendLine(array $attributes = []): BankTransaction
    {
        return BankTransaction::create(array_merge([
            'source' => BankTransaction::SOURCE_WISE,
            'source_id' => 'WISE-'.uniqid(),
            'description' => 'Card transaction issued by Wa Sweets',
            'amount' => -11.50,
            'currency' => 'AUD',
            'type' => BankTransaction::TYPE_DEBIT,
            'payee_name' => 'Wa Sweets',
            'transaction_date' => Carbon::parse('2026-10-06'),
            'status' => BankTransaction::STATUS_PENDING,
        ], $attributes));
    }

    public function test_an_advance_posts_the_receivable_and_matches(): void
    {
        $jane = $this->employee();
        $line = $this->personalSpendLine();

        $this->service->record($line, $this->operating->id, $jane->id, 'Personal card spend');

        $line->refresh();
        $this->assertTrue($line->isMatched());
        $this->assertSame('ledger', $line->matched_transaction_type);

        // Dr Employee Advances / Cr Bank — a receivable, never an
        // expense (the spend was not the business's) or equity.
        $advances = $this->service->advancesAccount($this->entity);
        $this->assertEqualsWithDelta(11.50, $this->balance($advances->code), 0.001);
        $this->assertEqualsWithDelta(-11.50, $this->balance(320), 0.001);
        $this->assertSame(Account::RECEIVABLE, $advances->account_type);

        // The line reconciles against the journal's own bank leg.
        $leg = Ledger::find($line->matched_transaction_id);
        $this->assertSame($this->operating->id, $leg->post_account);

        $check = app(ReconciliationService::class)->bankVsBooks();
        $this->assertEqualsWithDelta(0.0, $check['gap'], 0.001);

        // The tracked debt: outstanding, anchored to the bank line and
        // its journal, and pinned to the receivable account it posted
        // to (recovery credits it back there whatever the config says
        // later).
        $advance = EmployeeAdvance::firstOrFail();
        $this->assertEquals($jane->id, $advance->employee_id);
        $this->assertEquals(11.50, (float) $advance->amount);
        $this->assertTrue($advance->isOutstanding());
        $this->assertEquals($line->id, $advance->bank_transaction_id);
        $this->assertEquals($leg->transaction_id, $advance->ifrs_journal_id);
        $this->assertEquals($advances->id, $advance->ifrs_account_id);

        $this->assertDatabaseHas('reconciliation_history', [
            'bank_transaction_id' => $line->id,
            'action' => ReconciliationHistory::ACTION_MANUAL_MATCH,
            'status' => ReconciliationHistory::STATUS_SUCCESS,
        ]);
    }

    public function test_refusals_post_nothing(): void
    {
        $jane = $this->employee();

        $moneyIn = $this->personalSpendLine([
            'amount' => 11.50,
            'type' => BankTransaction::TYPE_CREDIT,
        ]);
        $alreadyMatched = $this->personalSpendLine();
        $alreadyMatched->update(['status' => BankTransaction::STATUS_MATCHED]);
        $foreignCurrency = $this->personalSpendLine(['currency' => 'USD']);
        $locked = $this->personalSpendLine(['transaction_date' => Carbon::parse('2026-10-02')]);
        FiscalPeriod::create([
            'name' => 'October 2026',
            'year' => 2026,
            'period_type' => 'monthly',
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-31',
            'is_locked' => true,
        ]);

        foreach ([
            [$moneyIn, $jane->id, 'money-in'],
            [$alreadyMatched, $jane->id, 'not pending'],
            [$foreignCurrency, $jane->id, 'currency'],
            [$locked, $jane->id, 'locked period'],
            [$this->personalSpendLine(), 999999, 'unknown employee'],
        ] as [$refusedLine, $employeeId, $case]) {
            try {
                $this->service->record($refusedLine, $this->operating->id, $employeeId);
                $this->fail("The {$case} line must refuse.");
            } catch (\InvalidArgumentException) {
                // expected — nothing below should have moved
            }
        }

        $this->assertEquals(0.0, $this->balance(320));
        $this->assertCount(0, EmployeeAdvance::get());
        $this->assertSame(0, Transaction::where('reference', 'like', EmployeeAdvanceService::REFERENCE_PREFIX.'%')->count());
    }

    public function test_re_recording_after_an_unmatch_re_matches_without_double_posting(): void
    {
        $jane = $this->employee();
        $line = $this->personalSpendLine();
        $this->service->record($line, $this->operating->id, $jane->id);

        // The service updates its own locked re-read, not this
        // instance — refresh before unlinking, the payroll settlement
        // suite's pattern.
        app(ReconciliationService::class)->unlinkTransaction($line->refresh());
        $this->assertSame(BankTransaction::STATUS_PENDING, $line->refresh()->status);

        $this->service->record($line->refresh(), $this->operating->id, $jane->id);

        $line->refresh();
        $this->assertTrue($line->isMatched());
        $this->assertSame(1, Transaction::where('reference', EmployeeAdvanceService::REFERENCE_PREFIX.$line->id)->count());
        $this->assertCount(1, EmployeeAdvance::get());
        $this->assertEqualsWithDelta(-11.50, $this->balance(320), 0.001);
    }

    public function test_re_matching_cannot_move_a_recorded_debt_to_another_employee(): void
    {
        // The advance belongs to who spent the money: re-recording the
        // line under a different employee would carry their recoveries
        // onto someone else's balance.
        $jane = $this->employee(['name' => 'Jane Worker']);
        $john = $this->employee(['name' => 'John Other']);
        $line = $this->personalSpendLine();
        $this->service->record($line, $this->operating->id, $jane->id);

        app(ReconciliationService::class)->unlinkTransaction($line->refresh());

        try {
            $this->service->record($line->refresh(), $this->operating->id, $john->id);
            $this->fail('Re-matching an advance to a different employee must refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('already belongs to Jane Worker', $e->getMessage());
        }

        $this->assertSame(BankTransaction::STATUS_PENDING, $line->refresh()->status);
        $this->assertSame($jane->id, EmployeeAdvance::firstOrFail()->employee_id);

        // The original employee re-matches fine.
        $this->service->record($line->refresh(), $this->operating->id, $jane->id);
        $this->assertTrue($line->refresh()->isMatched());
    }

    public function test_a_line_recorded_as_bank_fees_refuses_re_recording_as_an_advance(): void
    {
        // Unmatch leaves the fee journal alive; recording an advance
        // over it would move the bank twice and leave the fee legs
        // lingering unreconciled. Reverse that journal first.
        $jane = $this->employee();
        $line = $this->personalSpendLine();
        app(BankChargeService::class)->record($line, $this->operating->id);

        app(ReconciliationService::class)->unlinkTransaction($line->refresh());

        try {
            $this->service->record($line->refresh(), $this->operating->id, $jane->id);
            $this->fail('Re-recording a sibling recorder\'s line as an advance must refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('already has a recorded journal', $e->getMessage());
        }

        $this->assertSame(BankTransaction::STATUS_PENDING, $line->refresh()->status);
        $this->assertCount(0, EmployeeAdvance::get());
    }

    public function test_a_line_recorded_as_an_advance_refuses_re_recording_as_bank_fees(): void
    {
        // The mirror: the advance journal (and the debt it carries)
        // survive an unmatch — recording fees over the same line
        // would double-move the bank and leave the advance
        // outstanding against a second posting.
        $jane = $this->employee();
        $line = $this->personalSpendLine();
        $this->service->record($line, $this->operating->id, $jane->id);

        app(ReconciliationService::class)->unlinkTransaction($line->refresh());

        try {
            app(BankChargeService::class)->record($line->refresh(), $this->operating->id);
            $this->fail('Re-recording an advance line as bank fees must refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('already has a recorded journal', $e->getMessage());
        }

        $this->assertSame(BankTransaction::STATUS_PENDING, $line->refresh()->status);
        $this->assertCount(1, EmployeeAdvance::get());
    }

    public function test_the_card_hides_while_the_advance_storage_has_not_migrated(): void
    {
        // Payroll's tables can exist while the advance storage lags a
        // migration behind (module enabled, migrations pending): the
        // card must not offer a posting that cannot complete.
        Schema::drop('employee_advances');

        $this->assertTrue($this->service->employees($this->entity)->isEmpty());

        $this->actingAs($this->user)
            ->get(route('reconciliation.match', $this->personalSpendLine()))
            ->assertOk()
            ->assertDontSee(__('reconciliation.advance.title'), false);
    }

    public function test_a_reversed_transfer_journal_frees_the_line_for_an_advance(): void
    {
        // A transfer recorded over a personal spend, then reversed from
        // the unreconciled-movements panel: the -REV mirror killed
        // the books' movement, so the line is free to be recorded as
        // the advance it actually was — the guard looks at live
        // journals, not dead ones.
        $jane = $this->employee();
        $line = $this->personalSpendLine();

        $transfers = app(BankTransferService::class);
        $transfers->record($line, $this->operating->id, null, 'Recorded in error');
        $transfers->reverse((int) Transaction::query()->where('reference', 'XFER-'.$line->id)->value('id'));

        app(ReconciliationService::class)->unlinkTransaction($line->refresh());

        $this->service->record($line->refresh(), $this->operating->id, $jane->id);

        $this->assertTrue($line->refresh()->isMatched());
        $this->assertCount(1, EmployeeAdvance::get());
    }

    public function test_a_line_recorded_as_an_advance_refuses_re_recording_as_a_transfer(): void
    {
        // The third direction: the transfer recorder holds the same
        // no-double-post rule, so an unmatched advance line cannot
        // become an equity movement while its debt journal stays.
        $jane = $this->employee();
        $line = $this->personalSpendLine();
        $this->service->record($line, $this->operating->id, $jane->id);

        app(ReconciliationService::class)->unlinkTransaction($line->refresh());

        try {
            app(BankTransferService::class)->record($line->refresh(), $this->operating->id, null);
            $this->fail('Re-recording an advance line as a transfer must refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('already has a recorded journal', $e->getMessage());
        }

        $this->assertSame(BankTransaction::STATUS_PENDING, $line->refresh()->status);
        $this->assertCount(1, EmployeeAdvance::get());
    }

    public function test_a_line_that_claimed_the_other_transfer_side_refuses_re_recording_as_an_advance(): void
    {
        // The transfer journal carries the OTHER feed line's id: this
        // line claimed its opposite bank leg. After an unmatch, the
        // reference lookup alone would miss it — the unlink history
        // names the journal this line reconciled against, and the
        // advance refuses while that journal lives. Reversing the
        // transfer frees the line.
        $jane = $this->employee();
        $savings = Account::create([
            'name' => 'Savings Account',
            'account_type' => Account::BANK,
            'code' => 330,
            'currency_id' => $this->entity->currency_id,
            'entity_id' => $this->entity->id,
        ]);
        $inbound = BankTransaction::create([
            'source' => BankTransaction::SOURCE_WISE,
            'source_id' => 'WISE-'.uniqid(),
            'description' => 'Transfer to savings',
            'amount' => 11.50,
            'currency' => 'AUD',
            'type' => BankTransaction::TYPE_CREDIT,
            'transaction_date' => Carbon::parse('2026-10-06'),
            'status' => BankTransaction::STATUS_PENDING,
        ]);

        $transfers = app(BankTransferService::class);
        $transfers->record($inbound, $savings->id, $this->operating->id);

        // This line claims the operating-side leg of that journal —
        // one journal, two feed lines.
        $line = $this->personalSpendLine();
        $transfers->record($line, $this->operating->id, $savings->id);
        $this->assertSame(1, Transaction::query()->where('reference', 'like', 'XFER-%')->count());

        app(ReconciliationService::class)->unlinkTransaction($line->refresh());

        try {
            $this->service->record($line->refresh(), $this->operating->id, $jane->id);
            $this->fail('Recording an advance over the other side\'s live transfer journal must refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('already has a recorded journal', $e->getMessage());
        }

        $transfers->reverse((int) Transaction::query()->where('reference', 'XFER-'.$inbound->id)->value('id'));

        $this->service->record($line->refresh(), $this->operating->id, $jane->id);
        $this->assertTrue($line->refresh()->isMatched());
        $this->assertCount(1, EmployeeAdvance::get());
    }

    public function test_a_disabled_payroll_module_hides_and_refuses_the_card(): void
    {
        // The config guard: Payroll's provider merges its config only
        // when enabled — classes stay autoloadable with the module
        // off, so this (not class_exists) is what must gate the card
        // and the posting, or a table that does not exist gets
        // queried.
        config(['payroll.accounts.employee_advances' => null]);

        $this->assertTrue($this->service->employees($this->entity)->isEmpty());

        $this->actingAs($this->user)
            ->get(route('reconciliation.match', $this->personalSpendLine()))
            ->assertOk()
            ->assertDontSee(__('reconciliation.advance.title'), false);

        try {
            $this->service->record($this->personalSpendLine(), $this->operating->id, $this->employee()->id);
            $this->fail('Recording an advance without the Payroll module must refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(__('reconciliation.advance.error_payroll'), $e->getMessage());
        }
    }

    public function test_the_pay_run_recovers_the_advance_end_to_end(): void
    {
        // The loop the feature exists for: bank line → advance → pay
        // run deduction → recovered; reversing the run gives it back.
        $jane = $this->employee();
        $line = $this->personalSpendLine();
        $this->service->record($line, $this->operating->id, $jane->id);
        $advance = EmployeeAdvance::firstOrFail();

        $payroll = app(PayrollService::class);
        $run = $payroll->createRun([
            'frequency' => 'fortnightly',
            'period_start' => '2026-09-16',
            'period_end' => '2026-09-29',
            // Paid on the frozen "today" so the balance assertions at
            // now() see the posted legs.
            'payment_date' => '2026-10-06',
        ]);
        $payroll->addPayslip($run, $jane, 76, null, 11.50);
        $payroll->process($run);

        // 76h × $50 = $3,800 gross, PAYG $854, super $456, net $2,946
        // less the $11.50 deduction. The advance's Dr and the run's Cr
        // on 470 net to nothing; the bank moved both legs.
        $this->assertEqualsWithDelta(0.0, $this->balance(470), 0.001);
        $this->assertEqualsWithDelta(0.0, $this->balance(2235), 0.001);
        $this->assertEqualsWithDelta(-11.50 - 2934.50, $this->balance(320), 0.001);
        $this->assertFalse($advance->refresh()->isOutstanding());

        $payroll->reverse($run);

        $this->assertTrue($advance->refresh()->isOutstanding());
        $this->assertEqualsWithDelta(11.50, $this->balance(470), 0.001);
        $this->assertEqualsWithDelta(-11.50, $this->balance(320), 0.001);
    }

    public function test_non_financial_roles_never_see_or_post_the_advance(): void
    {
        // The card reads (and the route writes) Payroll's employee
        // data, which the Payroll module guards behind
        // admin/accountant everywhere — a role-less signed-in user
        // gets neither.
        $plain = User::factory()->create(['entity_id' => $this->entity->id]);
        $line = $this->personalSpendLine();

        $this->actingAs($plain)
            ->get(route('reconciliation.match', $line))
            ->assertOk()
            ->assertDontSee(__('reconciliation.advance.title'), false);

        $this->actingAs($plain)
            ->post(route('reconciliation.employee-advance', $line), [
                'employee_id' => 1,
                'bank_account_id' => $this->operating->id,
            ])
            ->assertForbidden();

        $this->assertSame(BankTransaction::STATUS_PENDING, $line->refresh()->status);
        $this->assertCount(0, EmployeeAdvance::get());
    }

    public function test_the_card_renders_for_money_out_lines_only(): void
    {
        $jane = $this->employee();

        $this->actingAs($this->user)
            ->get(route('reconciliation.match', $this->personalSpendLine()))
            ->assertOk()
            ->assertSee(__('reconciliation.advance.title'), false);

        $this->actingAs($this->user)
            ->get(route('reconciliation.match', $this->personalSpendLine([
                'amount' => 11.50,
                'type' => BankTransaction::TYPE_CREDIT,
            ])))
            ->assertOk()
            ->assertDontSee(__('reconciliation.advance.title'), false);
    }

    public function test_the_advance_posts_over_http(): void
    {
        $jane = $this->employee();
        $line = $this->personalSpendLine();

        $this->actingAs($this->user)
            ->post(route('reconciliation.employee-advance', $line), [
                'employee_id' => $jane->id,
                'bank_account_id' => $this->operating->id,
                'notes' => 'Personal card spend — recovering next pay run',
            ])
            ->assertRedirect(route('reconciliation.index'))
            ->assertSessionHas('success', __('reconciliation.advance.posted'));

        $this->assertTrue($line->refresh()->isMatched());
        $this->assertCount(1, EmployeeAdvance::get());
    }

    public function test_a_service_failure_flashes_the_generic_error(): void
    {
        $line = $this->personalSpendLine();

        $this->mock(EmployeeAdvanceService::class)
            ->shouldReceive('record')
            ->andThrow(new \RuntimeException('boom'));

        $this->actingAs($this->user)
            ->post(route('reconciliation.employee-advance', $line), [
                'employee_id' => 1,
                'bank_account_id' => $this->operating->id,
            ])
            ->assertSessionHas('error', __('reconciliation.action_failed'));
    }
}
