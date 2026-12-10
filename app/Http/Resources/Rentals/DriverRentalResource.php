<?php

namespace App\Http\Resources\Rentals;

use App\Models\RentalPeriod;
use App\Models\RentalStopRequest;
use Illuminate\Http\Request;

/** Réservation vue par le propriétaire du véhicule. */
class DriverRentalResource extends RentalResource
{
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'periods' => $this->schedule()->map(fn (RentalPeriod $p) => $this->periodLine($p))->all(),
            'payouts' => $this->payouts()->orderBy('sequence')->get()->map->only(['sequence', 'amount', 'due_at', 'status'])->all(),
            'commission_amount' => $this->commission_amount,
            'driver_amount' => $this->driver_amount,
            'blocked_until' => $this->blocked_until->toDateString(),
            'designated_driver_name' => $this->designated_driver_name,
            'designated_driver_phone' => $this->designated_driver_phone,
            'stop_request' => ($stop = $this->stopRequests()->where('requested_by', 'driver')
                ->where('status', '!=', RentalStopRequest::WITHDRAWN)->reorder('id', 'desc')->first()) ? [
                    'status' => $stop->status,
                    'reason' => $stop->reason,
                    'decision_reason' => $stop->decision_reason,
                ] : null,
            'customer' => [
                'name' => $this->customer?->name,
                'phone' => $this->sharesPhones() ? $this->customer?->phone : null,
            ],
        ];
    }
}
