<?php

namespace Modules\Reconciliation\Models;

use App\Models\Client;
use Database\Factories\BankTransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One imported bank statement line (Wise by default). Amounts are
 * signed by the import: credits positive, debits negative — callers
 * comparing or categorising them work in magnitudes. A pending line
 * awaits reconciliation; matching links it to the ledger-side record
 * it accounts for (a payment, bill payment, reimbursement or ledger
 * row) via matched_transaction_type/id, and ignored lines are parked
 * as non-business until restored.
 */
class BankTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'source',
        'source_id',
        'reference',
        'description',
        'amount',
        'currency',
        'type',
        'transaction_date',
        'created_at_source',
        'merchant_name',
        'payer_name',
        'payee_name',
        'client_id',
        'status',
        'matched_transaction_id',
        'matched_transaction_type',
        'matched_at',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'transaction_date' => 'date',
        'created_at_source' => 'datetime',
        'matched_at' => 'datetime',
    ];

    // Source constants
    const SOURCE_WISE = 'wise';

    const SOURCE_MANUAL = 'manual';

    // Status constants
    const STATUS_PENDING = 'PENDING';

    const STATUS_MATCHED = 'MATCHED';

    const STATUS_IGNORED = 'IGNORED';

    // Type constants
    const TYPE_DEBIT = 'DEBIT';

    const TYPE_CREDIT = 'CREDIT';

    /**
     * The factory stays in database/factories (core test tooling);
     * the default convention would look for it under the module
     * namespace.
     */
    protected static function newFactory()
    {
        return BankTransactionFactory::new();
    }

    /**
     * The one id every import path agrees on: Wise's CSV names a card
     * spend CARD_TRANSACTION-<n> while its camt.053/MT940 statements
     * name the same movement CARD-<n>, so the (source, source_id)
     * dedupe missed cross-format duplicates until Dec 2026 (eleven
     * phantom pending lines). Every importer canonicalises to the
     * shorter form before the dedupe lookup and the insert.
     */
    public static function canonicalSourceId(string $sourceId): string
    {
        return preg_replace('/^CARD_TRANSACTION-/', 'CARD-', $sourceId);
    }

    /**
     * Get the client associated with this bank transaction
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Scope for pending transactions
     */
    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Scope for matched transactions
     */
    public function scopeMatched($query)
    {
        return $query->where('status', self::STATUS_MATCHED);
    }

    /**
     * Scope for a specific source
     */
    public function scopeFromSource($query, string $source)
    {
        return $query->where('source', $source);
    }

    /**
     * Check if transaction is matched
     */
    public function isMatched(): bool
    {
        return $this->status === self::STATUS_MATCHED;
    }

    /**
     * Mark transaction as matched
     */
    public function markAsMatched(int $transactionId, string $transactionType): void
    {
        $this->update([
            'status' => self::STATUS_MATCHED,
            'matched_transaction_id' => $transactionId,
            'matched_transaction_type' => $transactionType,
            'matched_at' => now(),
        ]);
    }

    /**
     * Mark transaction as ignored
     */
    public function markAsIgnored(?string $notes = null): void
    {
        $this->update([
            'status' => self::STATUS_IGNORED,
            'notes' => $notes,
        ]);
    }
}
