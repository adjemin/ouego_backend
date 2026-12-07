<?php

namespace App\Rentals;

use App\Models\Engin;
use App\Models\RentalListing;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Véhicules réservables pour un besoin. Filtres et tris sont en SQL : aucun appel externe ici. */
class RentalSearch
{
    public const PER_PAGE = 20;

    public function __construct(private RentalAvailability $availability)
    {
    }

    /**
     * @param  array{type_engin: string, start_date: string, end_date: string, latitude: float, longitude: float,
     *     model?: ?string, max_day_price?: ?int, new_only?: bool, min_year?: ?int, sort?: ?string}  $criteria
     */
    public function search(array $criteria): LengthAwarePaginator
    {
        $start = Carbon::parse($criteria['start_date']);
        $end = Carbon::parse($criteria['end_date']);
        $days = RentalPricing::days($start, $end);

        $query = RentalListing::query()->with(['engin', 'photos'])->visible()
            ->withinReach($criteria['latitude'], $criteria['longitude'])
            ->where('min_days', '<=', $days)
            ->where(fn ($q) => $q->whereNull('max_days')->orWhere('max_days', '>=', $days))
            ->whereHas('engin', fn ($q) => $q->where('type_engin', $criteria['type_engin'])
                ->when($criteria['model'] ?? null, fn ($q, $model) => $q->where('type_engin_model_slug', $model))
                ->when($criteria['min_year'] ?? null, fn ($q, $year) => $q->where('date_mise_en_production', '>=', "{$year}-01-01")))
            ->when($criteria['max_day_price'] ?? null, fn ($q, $price) => $q->where('day_price', '<=', $price))
            ->when($criteria['new_only'] ?? false, fn ($q) => $q->where('condition', RentalListing::CONDITION_NEW)->where('is_new_verified', true));

        $this->availability->whereFree($query, $start, $end);

        match ($criteria['sort'] ?? 'distance') {
            'price' => $query->orderBy('day_price'),
            'year' => $query->orderByDesc(Engin::select('date_mise_en_production')->whereColumn('engins.id', 'rental_listings.engin_id')),
            // Un chauffeur qui a annulé une réservation confirmée passe après les autres
            default => $query->orderByRaw('COALESCE(demoted_until > ?, false)', [now()]),
        };

        return $query
            ->orderByRaw('ST_Distance(departure_point, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography)', [$criteria['longitude'], $criteria['latitude']])
            ->orderBy('rental_listings.id')
            ->paginate(self::PER_PAGE);
    }
}
