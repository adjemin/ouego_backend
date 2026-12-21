<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Photo d'état des lieux, à la livraison ou au retour du véhicule. */
class RentalPhoto extends Model
{
    const DELIVERY = 'delivery';
    const RETURN = 'return';

    protected $fillable = ['rental_id', 'kind', 'url'];

    protected $casts = ['rental_id' => 'integer'];
}
