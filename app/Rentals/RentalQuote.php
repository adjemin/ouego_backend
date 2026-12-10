<?php

namespace App\Rentals;

/** Prix d'une location, en XOF entiers. */
final class RentalQuote
{
    public function __construct(
        public readonly int $days,
        public readonly int $unitPrice,
        public readonly int $rentalAmount,
        public readonly float $distanceKm,
        public readonly int $kmPrice,
        public readonly int $deliveryAmount,
        public readonly int $totalAmount,
        public readonly int $commissionAmount,
        public readonly int $driverAmount,
    ) {
        $this->firstPaymentAmount = min($days, RentalMarketplace::PERIOD_DAYS) * $unitPrice + $deliveryAmount;
    }

    /** Payé à la réservation : la période 1 (7 jours au plus) et la livraison. */
    public readonly int $firstPaymentAmount;

    /** Clés identiques aux colonnes de rentals. */
    public function toArray(): array
    {
        return [
            'days' => $this->days,
            'unit_price' => $this->unitPrice,
            'rental_amount' => $this->rentalAmount,
            'distance_km' => $this->distanceKm,
            'km_price' => $this->kmPrice,
            'delivery_amount' => $this->deliveryAmount,
            'total_amount' => $this->totalAmount,
            'commission_amount' => $this->commissionAmount,
            'driver_amount' => $this->driverAmount,
        ];
    }
}
