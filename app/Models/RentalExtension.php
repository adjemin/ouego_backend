<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Demande de prolongation : le chauffeur l'accepte sous 2 h ; les jours demandés restent retenus pendant l'attente. */
class RentalExtension extends Model
{
    const PENDING = 'PENDING';
    const ACCEPTED = 'ACCEPTED';
    const REFUSED = 'REFUSED';
    const EXPIRED = 'EXPIRED';
    const CANCELLED = 'CANCELLED';

    protected $attributes = ['status' => self::PENDING];

    protected $fillable = [
        'rental_id', 'previous_end_date', 'new_end_date', 'days', 'unit_price', 'amount', 'status', 'respond_by', 'answered_at',
    ];

    protected $casts = [
        'rental_id' => 'integer',
        'previous_end_date' => 'date:Y-m-d',
        'new_end_date' => 'date:Y-m-d',
        'days' => 'integer',
        'unit_price' => 'integer',
        'amount' => 'integer',
        'respond_by' => 'datetime',
        'answered_at' => 'datetime',
    ];

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class);
    }
}
