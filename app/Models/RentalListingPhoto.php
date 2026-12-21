<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RentalListingPhoto extends Model
{
    const POSITIONS = ['front', 'back', 'side', 'interior', 'bucket'];

    protected $fillable = ['rental_listing_id', 'url', 'position', 'sort_order'];

    protected $casts = ['rental_listing_id' => 'integer', 'sort_order' => 'integer'];
}
