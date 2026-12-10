<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Versement au portefeuille du chauffeur, crédité à partir de due_at s'il n'est pas bloqué. */
class RentalPayout extends Model
{
    const PENDING = 'PENDING';
    const HELD = 'HELD';
    const PAID = 'PAID';
    const CANCELLED = 'CANCELLED';

    protected $attributes = ['status' => self::PENDING, 'sequence' => 1];

    protected $fillable = [
        'rental_id', 'rental_period_id', 'sequence', 'driver_id', 'amount', 'due_at', 'status', 'paid_at', 'held_by', 'held_at', 'hold_reason',
    ];

    protected $casts = [
        'rental_id' => 'integer',
        'rental_period_id' => 'integer',
        'sequence' => 'integer',
        'driver_id' => 'integer',
        'amount' => 'integer',
        'due_at' => 'datetime',
        'paid_at' => 'datetime',
        'held_by' => 'integer',
        'held_at' => 'datetime',
    ];

    public function period(): BelongsTo
    {
        return $this->belongsTo(RentalPeriod::class, 'rental_period_id');
    }

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class);
    }
}
