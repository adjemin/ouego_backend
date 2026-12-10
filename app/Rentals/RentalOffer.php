<?php

namespace App\Rentals;

use App\Models\RentalListing;
use App\Models\TypeEnginModel;
use App\Payments\Exceptions\PaymentProviderUnavailable;
use App\Payments\PaymentGatewayManager;
use App\Utilities\GoogleMapsAPIUtils;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Une annonce chiffrée pour des dates, un créneau et un chantier donnés. Les distances par la route de toutes
 * les annonces sont demandées ensemble ; la ville du chantier ne l'est que si elle peut changer le résultat.
 */
final class RentalOffer
{
    private function __construct(
        /** Null si la distance par la route ou le prix au km est inconnu : la réservation est alors impossible. */
        public readonly ?RentalQuote $quote,
        public readonly float $straightKm,
        public readonly bool $isOutOfCity,
        public readonly ?string $siteCity,
        public readonly ?int $driverExpensesPerDay,
        public readonly bool $isPayableOnline,
        /** @var list<array{label: string, amount: int}> */
        public readonly array $paymentSchedule = [],
    ) {
    }

    public static function for(RentalListing $listing, Carbon $start, Carbon $end, string $shift, float $latitude, float $longitude): self
    {
        return self::forMany(collect([$listing]), $start, $end, $shift, $latitude, $longitude)[$listing->id];
    }

    /**
     * @param  Collection<int, RentalListing>  $listings
     * @return array<int, self> par identifiant d'annonce
     */
    public static function forMany(Collection $listings, Carbon $start, Carbon $end, string $shift, float $latitude, float $longitude): array
    {
        if ($listings->isEmpty()) {
            return [];
        }

        $roadKm = app(RoadDistance::class)->toSite(
            $listings->mapWithKeys(fn (RentalListing $l) => [$l->id => [$l->departure_latitude, $l->departure_longitude]])->all(),
            $latitude, $longitude,
        );
        $straightKm = $listings->mapWithKeys(fn (RentalListing $l) => [$l->id => GoogleMapsAPIUtils::distanceHaversine(
            $l->departure_latitude, $l->departure_longitude, $latitude, $longitude,
        )]);
        $models = TypeEnginModel::whereIn('slug', $listings->map(fn (RentalListing $l) => $l->engin?->type_engin_model_slug)->filter())
            ->get()->keyBy('slug');

        $radius = RentalMarketplace::sameCityRadiusKm();
        $siteCity = $straightKm->max() >= $radius ? app(CityResolver::class)->cityAt($latitude, $longitude) : null;
        $days = RentalPricing::days($start, $end);
        $commission = RentalMarketplace::commission();
        $expenses = RentalMarketplace::driverExpensesPerDay();
        $limit = self::onlineLimit();

        return $listings->mapWithKeys(function (RentalListing $listing) use ($roadKm, $straightKm, $models, $radius, $siteCity, $days, $shift, $commission, $expenses, $limit, $start, $end) {
            $model = $models->get($listing->engin?->type_engin_model_slug);
            $kmPrice = $model ? RentalPricing::kmPrice($model) : null;
            $distance = $roadKm[$listing->id];

            $quote = $distance !== null && $kmPrice !== null
                ? RentalPricing::quote($listing->day_price, $listing->night_price, $shift, $days, $distance, $kmPrice, $commission)
                : null;
            $outOfCity = $straightKm[$listing->id] >= $radius && ! self::sameCity($listing->city, $siteCity);

            return [$listing->id => new self(
                $quote,
                $straightKm[$listing->id],
                $outOfCity,
                $siteCity,
                $outOfCity ? $expenses : null,
                // Chaque période se paie à part : seule la première, la plus chère, doit passer sous le plafond
                $quote !== null && $quote->firstPaymentAmount <= $limit,
                $quote ? RentalSchedule::preview($start, $end, $quote->unitPrice, $quote->deliveryAmount) : [],
            )];
        })->all();
    }

    /** Une ville inconnue n'est jamais la même : seule la distance décide. */
    private static function sameCity(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }

    /** Plafond d'un paiement chez l'opérateur actif ; 0 si aucun paiement en ligne n'est possible. */
    private static function onlineLimit(): int
    {
        try {
            return app(PaymentGatewayManager::class)->active()->maxAmount();
        } catch (PaymentProviderUnavailable) {
            return 0;
        }
    }
}
