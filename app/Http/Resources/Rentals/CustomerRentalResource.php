<?php

namespace App\Http\Resources\Rentals;

use App\Models\RentalPeriod;
use App\Rentals\RentalCancellation;
use App\Rentals\RentalPeriods;
use App\Rentals\RentalStop;
use Illuminate\Http\Request;

/** Réservation vue par le client : sans la commission ni la part du chauffeur. */
class CustomerRentalResource extends RentalResource
{
    public const RELATIONS = [...parent::RELATIONS, 'payment'];

    public function toArray(Request $request): array
    {
        $periods = $this->schedule();
        $periodsApi = app(RentalPeriods::class);

        return parent::toArray($request) + [
            'periods' => $periods->map(fn (RentalPeriod $p) => $this->periodLine($p) + [
                'due_at' => $p->due_at,
                'is_payable' => $periodsApi->isPayable($this->resource, $p, $periods),
            ])->all(),
            'summary' => [
                'total' => $this->total_amount,
                'paid' => (int) $periods->where('status', RentalPeriod::PAID)->sum('amount'),
                'remaining' => (int) $periods->where('status', RentalPeriod::UNPAID)->sum('amount'),
                'refunded' => (int) $periods->sum('refund_amount'),
            ],
            'payment_expires_at' => $this->payment_expires_at,
            'refund_amount' => $this->refund_amount,
            'cancellation_refund' => app(RentalCancellation::class)->customerRefund($this->resource),
            'stop_refund' => app(RentalStop::class)->customerRefund($this->resource),
            'driver' => [
                'name' => $this->sharesPhones() ? ($this->designated_driver_name ?? $this->driver?->name) : null,
                'phone' => $this->sharesPhones() ? ($this->designated_driver_phone ?? $this->driver?->phone) : null,
            ],
        ];
    }
}
