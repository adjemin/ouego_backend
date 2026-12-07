<?php

namespace App\Http\Resources\Rentals;

use App\Rentals\RentalCancellation;
use Illuminate\Http\Request;

/** Réservation vue par le client : sans la commission ni la part du chauffeur. */
class CustomerRentalResource extends RentalResource
{
    public const RELATIONS = [...parent::RELATIONS, 'payment'];

    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'payment_expires_at' => $this->payment_expires_at,
            'refund_amount' => $this->refund_amount,
            'cancellation_refund' => app(RentalCancellation::class)->customerRefund($this->resource),
            'driver' => [
                'name' => $this->sharesPhones() ? ($this->designated_driver_name ?? $this->driver?->name) : null,
                'phone' => $this->sharesPhones() ? ($this->designated_driver_phone ?? $this->driver?->phone) : null,
            ],
        ];
    }
}
