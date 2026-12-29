<?php

namespace Modules\Reconciliation\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Reconciliation\Models\BankTransaction;

/**
 * Clean up the phantom card lines an overlapping import created before
 * the restatement guard shipped (Dec 2026: eleven pending lines — Wise
 * restates a card movement with a re-prefixed id and different prose
 * across its formats, so the (source, source_id) dedupe missed them).
 * A pending card line whose movement an older line already carries is
 * the restatement and goes; the older line — whatever its status —
 * stays, as do pending lines with no older twin and lines already
 * matched or ignored since the import. Dry-run by default; --force
 * deletes, re-checking the pending status inside the transaction.
 */
class PruneImportDuplicates extends Command
{
    protected $signature = 'reconciliation:prune-import-duplicates
        {--force : Delete the restated lines instead of only listing them}';

    protected $description = 'Delete pending card lines an overlapping import restated with a new id (pre-fix duplicates)';

    public function handle(): int
    {
        $pairs = [];

        BankTransaction::query()
            ->where('source_id', 'like', 'CARD-%')
            ->where('status', BankTransaction::STATUS_PENDING)
            ->orderBy('id')
            ->chunk(500, function ($lines) use (&$pairs) {
                foreach ($lines as $line) {
                    $original = BankTransaction::findCardDuplicate(
                        $line->source_id,
                        $line->source,
                        $line->transaction_date,
                        (float) $line->amount,
                        $line->currency,
                        $line->type,
                        $line->id - 1,
                    );
                    if ($original !== null) {
                        $pairs[] = [$line, $original];
                    }
                }
            });

        if ($pairs === []) {
            $this->info('No restated card lines found — nothing to prune.');

            return Command::SUCCESS;
        }

        $this->table(
            ['pending line', 'pending id', 'date', 'amount', 'kept line', 'kept id', 'kept status'],
            array_map(fn ($pair) => [
                $pair[0]->id,
                $pair[0]->source_id,
                $pair[0]->transaction_date->format('Y-m-d'),
                $pair[0]->amount,
                $pair[1]->id,
                $pair[1]->source_id,
                $pair[1]->status,
            ], $pairs),
        );

        if (! $this->option('force')) {
            $this->info(count($pairs).' restated line(s) listed. Re-run with --force to delete them.');

            return Command::SUCCESS;
        }

        $removed = DB::transaction(function () use ($pairs) {
            $removed = 0;
            foreach ($pairs as [$line]) {
                // The status is re-checked at delete time: a line matched
                // or ignored since the listing is somebody's work, not
                // an import artifact.
                $removed += BankTransaction::query()
                    ->where('id', $line->id)
                    ->where('status', BankTransaction::STATUS_PENDING)
                    ->delete();
            }

            return $removed;
        });

        $this->info("Deleted {$removed} restated line(s); the older line for each movement was kept.");

        return Command::SUCCESS;
    }
}
