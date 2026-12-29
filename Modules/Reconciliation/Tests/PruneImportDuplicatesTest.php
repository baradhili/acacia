<?php

namespace Modules\Reconciliation\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Reconciliation\Models\BankTransaction;
use Tests\TestCase;

/**
 * The cleanup command for the pre-guard import duplicates:
 * reconciliation:prune-import-duplicates removes a pending card line
 * whose movement an older line already carries (Wise restates a card
 * movement with a re-prefixed id across its formats), keeps the older
 * line whatever its status, keeps pending lines with no older twin,
 * and never deletes a line that was matched or ignored since the
 * import — dry-run by default, --force deletes.
 */
class PruneImportDuplicatesTest extends TestCase
{
    use RefreshDatabase;

    private function line(array $attributes): BankTransaction
    {
        return BankTransaction::create(array_merge([
            'source' => BankTransaction::SOURCE_WISE,
            'description' => 'Card payment to Test Merchant — Travel',
            'amount' => -8.08,
            'currency' => 'AUD',
            'type' => BankTransaction::TYPE_DEBIT,
            'transaction_date' => '2026-09-14',
            'status' => BankTransaction::STATUS_PENDING,
        ], $attributes));
    }

    public function test_dry_run_lists_the_restated_line_but_deletes_nothing(): void
    {
        $original = $this->line(['source_id' => 'CARD-328964046', 'status' => BankTransaction::STATUS_MATCHED]);
        $restated = $this->line(['source_id' => 'CARD-4328964046']);

        $this->artisan('reconciliation:prune-import-duplicates')
            ->expectsOutputToContain('listed. Re-run with --force to delete them.')
            ->assertSuccessful();

        $this->assertTrue($original->exists() && $restated->refresh()->exists());
    }

    public function test_force_deletes_the_pending_restatement_and_keeps_the_original(): void
    {
        $original = $this->line(['source_id' => 'CARD-328964046', 'status' => BankTransaction::STATUS_MATCHED]);
        $restated = $this->line(['source_id' => 'CARD-4328964046']);

        $this->artisan('reconciliation:prune-import-duplicates', ['--force' => true])
            ->expectsOutputToContain('Deleted 1 restated line(s)')
            ->assertSuccessful();

        $this->assertNull(BankTransaction::find($restated->id));
        $this->assertNotNull(BankTransaction::find($original->id));
    }

    public function test_a_pending_line_without_an_older_twin_is_kept(): void
    {
        // The unmatched original the restatement guard must never
        // touch: no older line carries this movement, so it is real
        // work awaiting reconciliation, not an import artifact.
        $unique = $this->line(['source_id' => 'CARD-4430858560', 'amount' => -11.50, 'transaction_date' => '2026-10-06']);

        $this->artisan('reconciliation:prune-import-duplicates', ['--force' => true])
            ->expectsOutputToContain('No restated card lines found')
            ->assertSuccessful();

        $this->assertNotNull(BankTransaction::find($unique->id));
    }

    public function test_a_restated_line_matched_since_the_import_is_kept(): void
    {
        $original = $this->line(['source_id' => 'CARD-328964046']);
        $matchedSinceImport = $this->line(['source_id' => 'CARD-4328964046', 'status' => BankTransaction::STATUS_MATCHED]);

        $this->artisan('reconciliation:prune-import-duplicates', ['--force' => true])
            ->assertSuccessful();

        $this->assertTrue($original->exists() && $matchedSinceImport->exists());
    }

    public function test_transfer_lines_are_never_candidates(): void
    {
        // Two same-day same-amount transfers are distinct movements
        // with stable ids — the restatement guard is card-only.
        $one = $this->line(['source_id' => 'TRANSFER-111111111', 'description' => 'Payment one']);
        $two = $this->line(['source_id' => 'TRANSFER-222222222', 'description' => 'Payment two']);

        $this->artisan('reconciliation:prune-import-duplicates', ['--force' => true])
            ->expectsOutputToContain('No restated card lines found')
            ->assertSuccessful();

        $this->assertTrue($one->exists() && $two->exists());
    }
}
