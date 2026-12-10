<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Période de paiement d'une location (7 jours au plus) : une facture, un paiement, au plus un remboursement et au
 * plus un versement au chauffeur. La période 1 porte la livraison et la commission.
 */
class RentalPeriod extends Model
{
    const UNPAID = 'UNPAID';
    const PAID = 'PAID';
    const CANCELLED = 'CANCELLED';

    protected $attributes = ['status' => self::UNPAID, 'delivery_amount' => 0, 'commission_amount' => 0, 'refund_amount' => 0];

    protected $fillable = [
        'rental_id', 'sequence', 'start_date', 'end_date', 'days', 'unit_price', 'rental_amount', 'delivery_amount',
        'commission_amount', 'amount', 'due_at', 'status', 'invoice_id', 'payment_id', 'refund_amount',
        'reminded_72h_at', 'reminded_24h_at',
    ];

    protected $casts = [
        'rental_id' => 'integer',
        'sequence' => 'integer',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'days' => 'integer',
        'unit_price' => 'integer',
        'rental_amount' => 'integer',
        'delivery_amount' => 'integer',
        'commission_amount' => 'integer',
        'amount' => 'integer',
        'due_at' => 'datetime',
        'invoice_id' => 'integer',
        'payment_id' => 'integer',
        'refund_amount' => 'integer',
        'reminded_72h_at' => 'datetime',
        'reminded_24h_at' => 'datetime',
    ];

    /** Fin de la période : minuit après son dernier jour, 07h00 si la nuit est comprise. */
    public function endsAt(?string $shift = null): Carbon
    {
        $shift ??= $this->rental->shift;

        return Carbon::parse($this->end_date)->startOfDay()->addDay()->addHours($shift === Rental::SHIFT_DAY ? 0 : 7);
    }

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function payout(): HasOne
    {
        return $this->hasOne(RentalPayout::class);
    }
}
