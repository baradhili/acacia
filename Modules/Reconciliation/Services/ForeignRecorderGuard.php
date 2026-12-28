<?php

namespace Modules\Reconciliation\Services;

use IFRS\Models\Ledger;
use IFRS\Models\Transaction;
use IFRS\Scopes\EntityScope;
use Modules\Reconciliation\Models\BankTransaction;
use Modules\Reconciliation\Models\ReconciliationHistory;

/**
 * The no-double-post rule shared by the match screen's recorders
 * (transfer, payroll liability settlement, bank charge, employee
 * advance): a bank line a sibling recorder already holds a LIVE
 * journal for refuses re-recording, because unmatch returns the line
 * to pending without removing that journal — recording over it would
 * move the bank twice while the first classification's legs linger
 * unreconciled.
 *
 * Two ways a sibling journal can belong to this line:
 *
 *  1. By reference — every recorder keys its journal to the line id
 *     (XFER-42, PAYSET-42...). Transfer SPLITS extend the base
 *     reference (-2, -3...).
 *  2. By earlier match — a transfer journal posted from the OTHER
 *     side's feed line (XFER-{other id}) whose opposite bank leg
 *     this line claimed. The unlink history remembers that
 *     association: the last unmatch's previous ledger leg names the
 *     journal this line reconciled against.
 *
 * A journal carrying its -REV reversal mirror is dead — the books no
 * longer hold it — so the line is free either way. Each recorder
 * passes its own sibling prefixes; its own reference is never in the
 * list (its own idempotency path handles reuse).
 */
class ForeignRecorderGuard
{
    /**
     * @param  list<string>  $foreignPrefixes  the sibling recorders' journal reference prefixes
     * @param  callable(string): \InvalidArgumentException  $refuse  builds the refusal for a live reference
     */
    public static function assert($entity, BankTransaction $line, array $foreignPrefixes, callable $refuse): void
    {
        $references = Transaction::withoutGlobalScope(EntityScope::class)
            ->where('entity_id', $entity->id)
            ->where(function ($query) use ($foreignPrefixes, $line) {
                foreach ($foreignPrefixes as $prefix) {
                    $base = $prefix.$line->id;
                    $query->orWhere(function ($q) use ($base) {
                        $q->where('reference', $base)
                            ->orWhere('reference', 'like', $base.'-%');
                    });
                }
            })
            ->pluck('reference');

        // The journals this line's unmatches released, across ALL its
        // match cycles (not just the latest — an earlier foreign claim
        // stays live even after a later match elsewhere): a transfer
        // posted from the other side's feed line never carries THIS
        // line's id, but each match remembered it.
        $claimedLedgerIds = ReconciliationHistory::query()
            ->where('bank_transaction_id', $line->id)
            ->where('action', ReconciliationHistory::ACTION_UNMATCH)
            ->where('linked_transaction_type', 'ledger')
            ->pluck('linked_transaction_id')
            ->filter();
        if ($claimedLedgerIds->isNotEmpty()) {
            $claimedReferences = Transaction::withoutGlobalScope(EntityScope::class)
                ->whereIn('id', Ledger::whereIn('id', $claimedLedgerIds)->pluck('transaction_id'))
                ->where('entity_id', $entity->id)
                ->pluck('reference')
                ->filter()
                ->map(fn (string $reference) => str_ends_with($reference, '-REV')
                    ? substr($reference, 0, -4)
                    : $reference);
            $references = $references->merge($claimedReferences)->values();
        }

        // A journal is dead when its -REV mirror exists in the books —
        // looked up, not just in the collected set: the history-derived
        // reference's mirror is not part of this line's own scan.
        $mirrored = Transaction::withoutGlobalScope(EntityScope::class)
            ->where('entity_id', $entity->id)
            ->whereIn('reference', $references->map(fn (string $reference) => $reference.'-REV')->all())
            ->pluck('reference')
            ->map(fn (string $mirror) => substr($mirror, 0, -4));

        $live = $references
            ->filter(fn (string $reference) => self::matchesForeign($reference, $foreignPrefixes))
            ->reject(fn (string $reference) => str_ends_with($reference, '-REV'))
            ->reject(fn (string $reference) => $mirrored->contains($reference) || $references->contains($reference.'-REV'));

        if ($live->isNotEmpty()) {
            throw $refuse($live->first());
        }
    }

    /**
     * Whether the reference belongs to one of the sibling recorders —
     * either form of its base (this line's own, or — via the unlink
     * history — the other side's feed line).
     */
    protected static function matchesForeign(string $reference, array $foreignPrefixes): bool
    {
        foreach ($foreignPrefixes as $prefix) {
            if (str_starts_with($reference, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
