<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Demande de retrait du solde d'un chauffeur, payée par un transfert Mobile Money.
 */
class DriverWithdrawal extends Model
{
    public $table = 'driver_withdrawals';

    const REQUESTED = 'REQUESTED';
    const APPROVED = 'APPROVED';
    const PROCESSING = 'PROCESSING';
    const SUCCESSFUL = 'SUCCESSFUL';
    const FAILED = 'FAILED';
    const REJECTED = 'REJECTED';
    const CANCELLED = 'CANCELLED';

    /** États d'une demande encore en cours (un chauffeur n'en a qu'une à la fois). */
    const OPEN = [self::REQUESTED, self::APPROVED, self::PROCESSING, self::FAILED];

    public $fillable = [
        'driver_id',
        'transaction_id',
        'amount',
        'fee_amount',
        'net_amount',
        'currency_code',
        'payment_method',
        'recipient_phone',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'provider',
        'reference',
        'transfer_sequence',
        'provider_transfer_id',
        'attempts',
        'next_attempt_at',
        'last_error',
        'balance_released_at',
        'sent_at',
        'approved_notified_at',
    ];

    /** Champs techniques (suivi opérateur, revue admin) : jamais renvoyés à l'app chauffeur. */
    protected $hidden = [
        'last_error',
        'provider_transfer_id',
        'reviewed_by',
        'attempts',
        'next_attempt_at',
        'transfer_sequence',
        'approved_notified_at',
        'balance_released_at',
        'provider',
    ];

    protected $casts = [
        'driver_id' => 'integer',
        'transaction_id' => 'integer',
        'amount' => 'integer',
        'fee_amount' => 'integer',
        'net_amount' => 'integer',
        'reviewed_by' => 'integer',
        'attempts' => 'integer',
        'transfer_sequence' => 'integer',
        'reviewed_at' => 'datetime',
        'next_attempt_at' => 'datetime',
        'balance_released_at' => 'datetime',
        'sent_at' => 'datetime',
        'approved_notified_at' => 'datetime',
    ];

    /** Référence du transfert en cours chez l'opérateur. */
    public function providerReference(): string
    {
        return $this->reference.'-'.($this->transfer_sequence ?? 1);
    }

    /** Retrouve un retrait depuis la référence d'un de ses transferts (uniquement `WD-…-n`). */
    public static function findByProviderReference(?string $providerReference): ?self
    {
        if (! $providerReference || ! preg_match('/^(WD-.+)-\d+$/', $providerReference, $m)) {
            return null;
        }

        return static::where('reference', $m[1])->first();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
