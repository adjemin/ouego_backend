<?php

namespace App\Http\Resources\Rentals;

use Illuminate\Http\Request;

/** Réservation vue par le propriétaire du véhicule. */
class DriverRentalResource extends RentalResource
{
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'commission_amount' => $this->commission_amount,
            'driver_amount' => $this->driver_amount,
            'blocked_until' => $this->blocked_until->toDateString(),
            'designated_driver_name' => $this->designated_driver_name,
            'designated_driver_phone' => $this->designated_driver_phone,
            'customer' => [
                'name' => $this->customer?->name,
                'phone' => $this->sharesPhones() ? $this->customer?->phone : null,
            ],
        ];
    }
}
