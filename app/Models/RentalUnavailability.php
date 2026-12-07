<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Jours bloqués par le chauffeur pour un véhicule, bornes incluses. */
class RentalUnavailability extends Model
{
    protected $table = 'rental_unavailabilities';

    protected $fillable = ['rental_listing_id', 'start_date', 'end_date', 'reason'];

    protected $casts = [
        'rental_listing_id' => 'integer',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    public function listing(): BelongsTo
    {
        return $this->belongsTo(RentalListing::class, 'rental_listing_id');
    }
}
