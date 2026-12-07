<?php

namespace App\Rentals;

use App\Models\Rental;
use App\Models\TypeEnginModel;
use Carbon\Carbon;

/**
 * Total = jours × prix du créneau + livraison aller-retour (2 × distance par la route × prix au km du modèle).
 */
class RentalPricing
{
    /** Bornes incluses : du 10 au 12 = 3 jours. */
    public static function days(Carbon $start, Carbon $end): int
    {
        return (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;
    }

    public static function quote(
        int $dayPrice,
        ?int $nightPrice,
        string $shift,
        int $days,
        float $distanceKm,
        int $kmPrice,
        int $commission,
    ): RentalQuote {
        // Sans prix de nuit, la nuit est facturée au prix du jour
        $night = $nightPrice ?? $dayPrice;
        $unitPrice = match ($shift) {
            Rental::SHIFT_DAY => $dayPrice,
            Rental::SHIFT_NIGHT => $night,
            Rental::SHIFT_DOUBLE => $dayPrice + $night,
        };

        $distanceKm = round($distanceKm, 1);
        // Arrondi intermédiaire : une imprécision de calcul ne fait pas payer un franc de plus
        $delivery = (int) ceil(round(2 * $distanceKm * $kmPrice, 2));
        $rental = $days * $unitPrice;
        $total = $rental + $delivery;

        return new RentalQuote(
            $days, $unitPrice, $rental, $distanceKm, $kmPrice, $delivery, $total, $commission, max(0, $total - $commission),
        );
    }

    /** Prix au km du modèle, ou null s'il n'est pas configuré : le véhicule ne peut alors pas être loué. */
    public static function kmPrice(TypeEnginModel $model): ?int
    {
        $price = (int) round((float) ($model->transport_required_vehicule
            ? $model->transport_km_price_with_vehicule
            : $model->transport_km_price));

        return $price > 0 ? $price : null;
    }
}
