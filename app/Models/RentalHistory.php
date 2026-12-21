<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RentalHistory extends Model
{
    protected $fillable = ['rental_id', 'status', 'actor', 'actor_id', 'reason'];

    protected $casts = ['rental_id' => 'integer', 'actor_id' => 'integer'];
}
