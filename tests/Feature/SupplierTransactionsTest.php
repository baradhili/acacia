<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierTransactionsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Supplier $supplier;

    protected Supplier $otherSupplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->supplier = Supplier::create(['name' => 'Test Supplier']);
        $this->otherSupplier = Supplier::create(['name' => 'Other Supplier']);
    }

    public function test_supplier_transactions_page_requires_authentication(): void
    {
        $response = $this->get(route('suppliers.transactions', $this->supplier));

        $response->assertRedirect('/login');
    }

    public function test_supplier_show_lists_bills_and_payments_with_links(): void
    {
        $bill = Bill::createWithUniqueNumber([
            'supplier_id' => $this->supplier->id,
            'bill_date' => now()->subDays(5)->toDateString(),
            'total' => 110,
        ]);
        $payment = BillPayment::createWithUniqueNumber([
            'supplier_id' => $this->supplier->id,
            'amount' => 110,
            'payment_date' => now()->toDateString(),
            'paid_by' => $this->user->id,
            'payment_method' => BillPayment::METHOD_BANK_TRANSFER,
            'status' => 'completed',
        ]);

        $response = $this->actingAs($this->user)->get(route('suppliers.show', $this->supplier));

        $response->assertOk();
        $response->assertSee($bill->bill_number);
        $response->assertSee($payment->payment_number);
        // Each row links into its own document screen.
        $response->assertSee(route('bills.show', ['bill' => $bill->id]));
        $response->assertSee(route('bill-payments.show', ['bill_payment' => $payment->id]));
        // The panel links to the full per-supplier listing.
        $response->assertSee(route('suppliers.transactions', $this->supplier));
    }

    public function test_supplier_transactions_page_merges_bills_and_payments_newest_first(): void
    {
        $oldest = Bill::createWithUniqueNumber([
            'supplier_id' => $this->supplier->id,
            'bill_date' => now()->subDays(10)->toDateString(),
            'total' => 50,
        ]);
        $newest = BillPayment::createWithUniqueNumber([
            'supplier_id' => $this->supplier->id,
            'amount' => 50,
            'payment_date' => now()->toDateString(),
            'paid_by' => $this->user->id,
            'payment_method' => BillPayment::METHOD_BANK_TRANSFER,
            'status' => 'completed',
        ]);
        $stranger = Bill::createWithUniqueNumber([
            'supplier_id' => $this->otherSupplier->id,
            'bill_date' => now()->toDateString(),
            'total' => 999,
        ]);

        $response = $this->actingAs($this->user)->get(route('suppliers.transactions', $this->supplier));

        $response->assertOk();
        // Both document kinds in one stream, newest date first.
        $response->assertSeeInOrder([$newest->payment_number, $oldest->bill_number]);
        // Other suppliers' documents stay out.
        $response->assertDontSee($stranger->bill_number);
    }

    public function test_supplier_transactions_page_shows_empty_state_without_activity(): void
    {
        $response = $this->actingAs($this->user)->get(route('suppliers.transactions', $this->supplier));

        $response->assertOk();
        $response->assertSee(__('suppliers.transactions.none'));
    }
}
