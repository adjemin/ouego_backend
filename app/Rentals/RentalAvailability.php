<?php

namespace App\Rentals;

use App\Models\DeliveryType;
use App\Models\Order;
use App\Models\Rental;
use App\Models\RentalExtension;
use App\Models\RentalListing;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Seule règle qui décide si un véhicule et son chauffeur sont libres. La recherche, la réservation et
 * l'acceptation passent par les mêmes conditions SQL. Toutes les périodes sont en jours, bornes incluses.
 * Une réservation confiée à un conducteur désigné, ou terminée, n'occupe que son véhicule, pas le propriétaire.
 */
class RentalAvailability
{
    /** Garde les annonces libres sur toute la période. */
    public function whereFree(Builder $listings, Carbon $start, Carbon $end): Builder
    {
        return $this->constrain($listings, $start, $end, null);
    }

    /** @param bool $ownerDrives false si un autre conducteur est désigné : seul le véhicule doit être libre */
    public function isFree(RentalListing $listing, Carbon $start, Carbon $end, ?int $exceptRentalId = null, bool $ownerDrives = true): bool
    {
        return $this->constrain(RentalListing::query(), $start, $end, $exceptRentalId, ownerDrives: $ownerDrives)->whereKey($listing->id)->exists();
    }

    /**
     * Jours ajoutés par une prolongation (et leur remise en état) libres pour le véhicule, et pour le propriétaire s'il
     * conduit lui-même, en dehors de la location elle-même.
     */
    public function isFreeForExtension(Rental $rental, Carbon $newEnd): bool
    {
        $turnaround = (int) $rental->end_date->diffInDays($rental->blocked_until);
        $from = $rental->end_date->copy()->addDay();

        return $this->constrain(RentalListing::query(), $from, $newEnd, $rental->id, $newEnd->copy()->addDays($turnaround)->toDateString(), $rental->isDrivenByOwner())
            ->whereKey($rental->rental_listing_id)->exists();
    }

    /**
     * Dernier jour occupé par une course non terminée (elle occupe à partir d'aujourd'hui) : aujourd'hui, demain
     * pour une course de nuit, le samedi de sa semaine pour une course en semaine. En retard, elle occupe aujourd'hui.
     */
    public static function orderWindowEnd(?string $deliveryTypeCode, Carbon $confirmedAt): Carbon
    {
        $today = Carbon::today();

        return match ($deliveryTypeCode) {
            DeliveryType::TYPE_DE_NUIT => $today->addDay(),
            DeliveryType::TYPE_DE_SEMAINE => $confirmedAt->copy()->startOfDay()
                ->addDays(Carbon::SATURDAY - $confirmedAt->dayOfWeek)->max($today),
            default => $today,
        };
    }

    public function driverHasRental(int $driverId, Carbon $from, Carbon $to): bool
    {
        return $this->overlapping(Rental::query(), $from, $to)->where('driver_id', $driverId)->exists();
    }

    /** La commande tombe-t-elle sur une réservation du chauffeur ? Ancienne location : ses dates. Course : sa fenêtre. */
    public function orderConflictsWithRental(Order $order, int $driverId): bool
    {
        if (! $order->is_location) {
            return $this->driverHasRental($driverId, Carbon::today(), self::orderWindowEnd($order->delivery_type_code, $order->confirmedAt()));
        }

        return $order->orderItems()->whereNotNull('location_start_date')->whereNotNull('location_end_date')->get()
            ->contains(fn ($item) => $this->driverHasRental(
                $driverId, Carbon::parse($item->location_start_date), Carbon::parse($item->location_end_date),
            ));
    }

    /** Retire d'une recherche de chauffeurs ceux qui ont une réservation sur la période. */
    public function excludeDriversWithRental(Builder $drivers, Carbon $from, Carbon $to): Builder
    {
        return $drivers->whereNotExists(
            $this->overlapping(Rental::query(), $from, $to)->whereColumn('rentals.driver_id', 'drivers.id')->toBase()
        );
    }

    /** @return list<string> jours occupés du mois (Y-m-d), pour le calendrier de la fiche */
    public function unavailableDays(RentalListing $listing, Carbon $month): array
    {
        $first = $month->copy()->startOfMonth();
        $last = $month->copy()->endOfMonth()->startOfDay();

        $days = [];
        foreach ($this->busyPeriods($listing, $first, $last) as [$from, $to]) {
            for ($day = Carbon::parse($from)->max($first); $day->lte(Carbon::parse($to)->min($last)); $day = $day->copy()->addDay()) {
                $days[$day->toDateString()] = true;
            }
        }
        ksort($days);

        return array_keys($days);
    }

    private function constrain(Builder $listings, Carbon $start, Carbon $end, ?int $exceptRentalId, ?string $frozen = null, bool $ownerDrives = true): Builder
    {
        [$from, $to] = [$start->toDateString(), $end->toDateString()];
        $others = fn () => Rental::query()->whereIn('rentals.status', Rental::ACTIVE)
            ->when($exceptRentalId, fn ($q) => $q->where('rentals.id', '<>', $exceptRentalId));
        $extensions = fn () => $this->pendingExtensions()
            ->when($exceptRentalId, fn ($q) => $q->where('rentals.id', '<>', $exceptRentalId));

        // Une réservation existante garde la remise en état fixée à sa création
        $frozen ??= $exceptRentalId ? Rental::whereKey($exceptRentalId)->first()?->blocked_until->toDateString() : null;
        $vehicleUntil = $frozen !== null ? '?::date' : '?::date + rental_listings.turnaround_days';

        $listings
            // Véhicule : remise en état des autres réservations et de celle-ci comprises
            ->whereNotExists($others()->whereColumn('rentals.engin_id', 'rental_listings.engin_id')
                ->when($frozen,
                    fn ($q) => $q->where('rentals.start_date', '<=', $frozen),
                    fn ($q) => $q->whereRaw('rentals.start_date <= ?::date + rental_listings.turnaround_days', [$to]))
                ->where('rentals.blocked_until', '>=', $from)->toBase())
            // Prolongations en attente : leurs jours sont retenus jusqu'à la réponse du chauffeur
            ->whereNotExists($extensions()->whereColumn('rentals.engin_id', 'rental_listings.engin_id')
                ->whereRaw("rental_extensions.previous_end_date + 1 <= {$vehicleUntil}", [$frozen ?? $to])
                ->whereRaw('rental_extensions.new_end_date + (rentals.blocked_until - rentals.end_date) >= ?::date', [$from]))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('rental_unavailabilities')
                ->whereColumn('rental_unavailabilities.rental_listing_id', 'rental_listings.id')
                ->where('rental_unavailabilities.start_date', '<=', $to)
                ->where('rental_unavailabilities.end_date', '>=', $from));

        if (! $ownerDrives) {
            return $listings;
        }

        return $listings
            // Chauffeur : réservations non terminées qu'il conduit et leurs prolongations en attente, anciennes locations, courses
            ->whereNotExists($extensions()->whereNull('rentals.designated_driver_phone')->whereIn('rentals.status', Rental::IN_PROGRESS)
                ->whereColumn('rentals.driver_id', 'rental_listings.driver_id')
                ->whereRaw('rental_extensions.previous_end_date + 1 <= ?::date', [$to])
                ->where('rental_extensions.new_end_date', '>=', $from))
            ->whereNotExists($others()->occupyingOwner()->whereColumn('rentals.driver_id', 'rental_listings.driver_id')
                ->where('rentals.start_date', '<=', $to)
                ->where('rentals.end_date', '>=', $from)->toBase())
            ->whereNotExists($this->legacyRentals($from, $to)->whereColumn('orders.driver_id', 'rental_listings.driver_id')->toBase())
            ->when($to >= Carbon::today()->toDateString(), fn ($q) => $q->whereNotExists(
                $this->rides()->whereColumn('orders.driver_id', 'rental_listings.driver_id')
                    ->whereRaw($this->orderWindowEndSql().' >= ?::date', [...$this->orderWindowEndBindings(), $from])->toBase()
            ));
    }

    /** Prolongations en attente de réponse, avec leur location (pour le véhicule et le chauffeur). */
    private function pendingExtensions(): \Illuminate\Database\Query\Builder
    {
        return DB::table('rental_extensions')->select(DB::raw(1))
            ->join('rentals', 'rentals.id', '=', 'rental_extensions.rental_id')
            ->where('rental_extensions.status', RentalExtension::PENDING)
            ->where('rental_extensions.respond_by', '>', now())
            ->whereIn('rentals.status', Rental::ACTIVE);
    }

    /** Réservations de la période qui occupent leur propriétaire. */
    private function overlapping(Builder $rentals, Carbon $from, Carbon $to): Builder
    {
        return $rentals->occupyingOwner()
            ->where('rentals.start_date', '<=', $to->toDateString())
            ->where('rentals.end_date', '>=', $from->toDateString());
    }

    /** Locations de l'ancien parcours (commandes), ni terminées ni annulées, qui touchent la période. */
    private function legacyRentals(string $from, string $to): Builder
    {
        return Order::query()->inProgress()->where('orders.is_location', true)
            ->whereHas('orderItems', fn ($q) => $q->where('location_start_date', '<=', $to)->where('location_end_date', '>=', $from));
    }

    /** Courses et livraisons d'agrégats attribuées et non terminées. */
    private function rides(): Builder
    {
        return Order::query()->inProgress()
            ->where(fn ($q) => $q->where('orders.is_location', false)->orWhereNull('orders.is_location'));
    }

    /** Même règle que orderWindowEnd(), en SQL. */
    private function orderWindowEndSql(): string
    {
        $confirmed = 'COALESCE(orders.order_date, orders.created_at)';

        return "CASE orders.delivery_type_code
            WHEN ? THEN ?::date + 1
            WHEN ? THEN GREATEST(?::date, {$confirmed}::date + (6 - EXTRACT(DOW FROM {$confirmed})::int))
            ELSE ?::date END";
    }

    private function orderWindowEndBindings(): array
    {
        $today = Carbon::today()->toDateString();

        return [DeliveryType::TYPE_DE_NUIT, $today, DeliveryType::TYPE_DE_SEMAINE, $today, $today];
    }

    /** @return Collection<int, array{0: string|Carbon, 1: string|Carbon}> */
    private function busyPeriods(RentalListing $listing, Carbon $first, Carbon $last): Collection
    {
        [$from, $to] = [$first->toDateString(), $last->toDateString()];
        $today = Carbon::today();

        return collect()
            ->concat(Rental::whereIn('status', Rental::ACTIVE)->where('engin_id', $listing->engin_id)
                ->where('start_date', '<=', $to)->where('blocked_until', '>=', $from)
                ->get()->map(fn (Rental $r) => [$r->start_date, $r->blocked_until]))
            ->concat($this->overlapping(Rental::query(), $first, $last)->where('driver_id', $listing->driver_id)
                ->get()->map(fn (Rental $r) => [$r->start_date, $r->end_date]))
            ->concat(RentalExtension::where('status', RentalExtension::PENDING)->where('respond_by', '>', now())
                ->whereHas('rental', fn ($q) => $q->whereIn('status', Rental::ACTIVE)
                    ->where(fn ($r) => $r->where('engin_id', $listing->engin_id)
                        ->orWhere(fn ($o) => $o->occupyingOwner()->where('driver_id', $listing->driver_id))))
                ->get()->map(fn (RentalExtension $e) => [$e->previous_end_date->copy()->addDay(), $e->new_end_date]))
            ->concat($listing->unavailabilities()->where('start_date', '<=', $to)->where('end_date', '>=', $from)
                ->get()->map(fn ($u) => [$u->start_date, $u->end_date]))
            ->concat($this->legacyRentals($from, $to)->where('driver_id', $listing->driver_id)->with('orderItems')
                ->get()->flatMap->orderItems->filter(fn ($item) => $item->location_start_date && $item->location_end_date)
                ->map(fn ($item) => [$item->location_start_date, $item->location_end_date]))
            ->concat($this->rides()->where('driver_id', $listing->driver_id)
                ->get()->map(fn (Order $o) => [$today, self::orderWindowEnd($o->delivery_type_code, $o->confirmedAt())]));
    }
}
