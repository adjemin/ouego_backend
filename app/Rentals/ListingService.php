<?php

namespace App\Rentals;

use App\Models\Driver;
use App\Models\Engin;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\RentalUnavailability;
use App\Models\TypeEnginModel;
use App\Rentals\Exceptions\RentalRefused;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Cycle de vie d'une annonce côté chauffeur. La publication et le refus se font dans le dashboard.
 */
class ListingService
{
    /** Un changement de ces champs fait repasser l'annonce par la validation (les photos et le PDF des conditions aussi). */
    private const REVIEWED_FIELDS = ['day_price', 'night_price', 'condition', 'payload_tonnes', 'bucket_volume_m3', 'video_url'];

    /** Statuts où l'annonce a déjà été soumise : elle doit rester complète. */
    private const SUBMITTED = [RentalListing::PENDING_REVIEW, RentalListing::PUBLISHED, RentalListing::SUSPENDED];

    private const REQUIRED_CONDITIONS = ['fuel', 'usage_zone'];

    private const SUSPENDED_BY_OUEGO = 'Annonce suspendue par Ouego. Contactez le support pour la remettre en ligne';

    private const MIN_PHOTOS = 4;

    private const TIPPER = 'camion-benne';

    public function __construct(private CityResolver $cities)
    {
    }

    public function create(Driver $driver, array $data): RentalListing
    {
        $car = $this->ownCar($driver, (int) $data['engin_id']);

        try {
            return DB::transaction(function () use ($driver, $car, $data) {
                $listing = new RentalListing(Arr::except($data, ['photos', 'engin_id', 'safety_checklist']));
                $listing->engin_id = $car->id;
                $listing->driver_id = $driver->id;
                // Supprimer puis recréer l'annonce n'efface pas un recul dans la recherche
                $listing->demoted_until = RentalListing::where('engin_id', $car->id)->max('demoted_until');
                $this->checkDurations($listing);
                $listing->save();
                $this->replacePhotos($listing, $data['photos'] ?? []);
                $this->saveChecklist($car, $data);

                return $listing->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw new RentalRefused('Ce véhicule a déjà une annonce');
        }
    }

    public function update(RentalListing $listing, array $data): RentalListing
    {
        // Appel à Google hors de la transaction
        if (isset($data['departure_latitude'], $data['departure_longitude'])) {
            $data['city'] = $this->cities->cityAt((float) $data['departure_latitude'], (float) $data['departure_longitude']);
        }

        return DB::transaction(function () use ($listing, $data) {
            $listing = RentalListing::whereKey($listing->id)->lockForUpdate()->firstOrFail();
            $document = $listing->conditions['document_url'] ?? null;
            $listing->fill(Arr::except($data, ['photos', 'engin_id', 'safety_checklist']));
            $this->saveChecklist($listing->engin()->first(), $data);
            if ($listing->video_url === null) {
                $listing->video_duration_seconds = null;
            }
            $this->checkDurations($listing);

            $needsReview = $listing->isDirty(self::REVIEWED_FIELDS) || $document !== ($listing->conditions['document_url'] ?? null);
            if ($listing->isDirty('condition')) {
                $listing->is_new_verified = false;
            }
            if (array_key_exists('photos', $data) && $this->photosChanged($listing, $data['photos'])) {
                $this->replacePhotos($listing, $data['photos']);
                $needsReview = true;
            }

            $listing->revision++;
            $listing->save();

            if (in_array($listing->status, self::SUBMITTED, true)) {
                $this->assertComplete($listing);
                // Suspendue par Ouego : elle le reste, l'admin relit l'annonce avant de la remettre en ligne
                if ($needsReview && ! $listing->isSuspendedByOuego()) {
                    $this->sendToReview($listing);
                }
            }

            return $listing->fresh();
        });
    }

    public function submit(RentalListing $listing): RentalListing
    {
        $city = $listing->city;
        if ($city === null && $listing->departure_latitude !== null && $listing->departure_longitude !== null) {
            $city = $this->cities->cityAt($listing->departure_latitude, $listing->departure_longitude);
        }

        return $this->transition($listing, [RentalListing::DRAFT, RentalListing::REJECTED], 'Cette annonce a déjà été soumise',
            function (RentalListing $listing) use ($city) {
                $this->assertComplete($listing);
                $listing->city ??= $city;
                $this->sendToReview($listing);
            });
    }

    public function suspend(RentalListing $listing): RentalListing
    {
        return $this->transition($listing, [RentalListing::PUBLISHED], 'Seule une annonce publiée peut être suspendue',
            fn (RentalListing $listing) => $listing->update(['status' => RentalListing::SUSPENDED]));
    }

    public function resume(RentalListing $listing): RentalListing
    {
        return $this->transition($listing, [RentalListing::SUSPENDED], 'Cette annonce n\'est pas suspendue',
            function (RentalListing $listing) {
                $this->assertNotSuspendedByOuego($listing);
                $listing->update(['status' => RentalListing::PUBLISHED]);
            });
    }

    /** Supprime l'annonce, ou l'archive si des réservations passées s'y rattachent. */
    public function delete(RentalListing $listing): void
    {
        DB::transaction(function () use ($listing) {
            // Même verrou que la réservation : l'une passe entièrement avant l'autre
            Driver::whereKey($listing->driver_id)->lockForUpdate()->first();
            $listing = RentalListing::whereKey($listing->id)->lockForUpdate()->firstOrFail();
            // Supprimer puis recréer l'annonce ferait oublier la suspension
            $this->assertNotSuspendedByOuego($listing);

            if ($listing->rentals()->whereIn('status', Rental::IN_PROGRESS)->exists()) {
                throw new RentalRefused("Ce véhicule a une réservation en cours ou à venir : vous pourrez supprimer l'annonce une fois la location terminée");
            }

            $listing->rentals()->exists()
                ? $listing->update(['status' => RentalListing::ARCHIVED])
                : $listing->delete();
        });
    }

    /** Bloque des jours. Les jours déjà réservés sont refusés ; ceux d'une remise en état peuvent être prolongés. */
    public function block(RentalListing $listing, Carbon $start, Carbon $end, ?string $reason): RentalUnavailability
    {
        return DB::transaction(function () use ($listing, $start, $end, $reason) {
            // Même verrou que la réservation : l'une passe entièrement avant l'autre
            Driver::whereKey($listing->driver_id)->lockForUpdate()->first();

            $booked = $listing->rentals()->whereIn('status', Rental::ACTIVE)
                ->where('start_date', '<=', $end->toDateString())
                ->where('end_date', '>=', $start->toDateString())
                ->exists();
            if ($booked) {
                throw new RentalRefused("Ces jours sont déjà réservés : annulez d'abord la réservation");
            }

            return $listing->unavailabilities()->create([
                'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'reason' => $reason,
            ]);
        });
    }

    public function unblock(RentalUnavailability $unavailability): void
    {
        $unavailability->delete();
    }

    /**
     * Papiers, type ou année du véhicule modifiés : Ouego doit relire l'annonce déjà soumise. Si un élément obligatoire
     * a été effacé, elle redevient un brouillon : le chauffeur la complète avant de la soumettre à nouveau.
     * Suspendue par Ouego, elle le reste.
     */
    public function vehicleChanged(Engin $car): void
    {
        DB::transaction(function () use ($car) {
            $listing = RentalListing::where('engin_id', $car->id)->whereIn('status', self::SUBMITTED)->lockForUpdate()->first();
            if ($listing) {
                $listing->revision++;
                match (true) {
                    $listing->isSuspendedByOuego() => $listing->save(),
                    $this->missing($listing) !== [] => $listing->fill(['status' => RentalListing::DRAFT])->save(),
                    default => $this->sendToReview($listing),
                };
            }
        });
    }

    /** Éléments obligatoires absents, sous des codes que l'app peut rattacher à ses champs. */
    public function missing(RentalListing $listing): array
    {
        $car = $listing->engin()->first();
        $positions = $listing->photos()->pluck('position');
        $conditions = $listing->conditions ?? [];

        $checks = [
            'day_price' => $listing->day_price !== null,
            'condition' => $listing->condition !== null,
            'payload_tonnes' => $listing->payload_tonnes !== null,
            'bucket_volume_m3' => $car?->type_engin !== self::TIPPER || $listing->bucket_volume_m3 !== null,
            'departure' => $listing->departure_latitude !== null && $listing->departure_longitude !== null && filled($listing->departure_address),
            'max_distance_km' => $listing->max_distance_km !== null,
            'photos' => $positions->count() >= self::MIN_PHOTOS,
            'photos.front' => $positions->contains('front'),
            'photos.back' => $positions->contains('back'),
            'photos.side' => $positions->contains('side'),
            'photos.interior' => $positions->contains('interior') || $positions->contains('bucket'),
            // Les annonces déjà envoyées avant son ajout restent modifiables et en ligne sans elle
            'safety_checklist' => in_array($listing->status, self::SUBMITTED, true) || $car?->safety_checklist !== null,
        ] + $this->vehicleChecks($car);
        foreach (self::REQUIRED_CONDITIONS as $field) {
            $checks["conditions.{$field}"] = ! empty($conditions[$field]);
        }

        return array_keys(array_filter($checks, fn (bool $ok) => ! $ok));
    }

    /** Conditions qui ne dépendent que du véhicule : vérifiables avant de créer l'annonce. */
    private function vehicleChecks(?Engin $car): array
    {
        $model = $car?->type_engin_model_slug ? TypeEnginModel::where('slug', $car->type_engin_model_slug)->first() : null;

        return [
            'year' => $car?->date_mise_en_production !== null,
            'immatriculation' => ! empty($car?->immatriculation),
            'carte_grise' => ! empty($car?->numero_carte_grise) && ! empty($car?->car_docs),
            'model' => $model !== null,
            'model_km_price' => $model === null || RentalPricing::kmPrice($model) !== null,
        ];
    }

    /**
     * Le véhicule peut-il recevoir une annonce ? À appeler avant d'ouvrir le formulaire.
     *
     * @return array{can_create: bool, listing: ?array, missing_details: array}
     */
    public function checkVehicle(Driver $driver, int $carId): array
    {
        $car = $this->ownCar($driver, $carId);
        $details = ListingGaps::explain(array_keys(array_filter($this->vehicleChecks($car), fn (bool $ok) => ! $ok)), $car);
        $listing = RentalListing::notArchived()->where('engin_id', $car->id)->first();

        return [
            'can_create' => ! $details && ! $listing,
            // Une seule annonce par véhicule : l'app rouvre celle-ci au lieu d'en créer une autre
            'listing' => $listing?->only(['id', 'status']),
            'missing_details' => $details,
        ];
    }

    private function ownCar(Driver $driver, int $carId): Engin
    {
        return Engin::whereKey($carId)->where('driver_id', (string) $driver->id)->first()
            ?? throw new RentalRefused('Véhicule introuvable', 404);
    }

    /** Ce qui manque, avec l'explication à afficher : connu dès le brouillon, sans attendre la soumission. */
    public function missingDetails(RentalListing $listing): array
    {
        return ListingGaps::explain($this->missing($listing), $listing->engin()->first());
    }

    private function assertComplete(RentalListing $listing): void
    {
        if ($details = $this->missingDetails($listing)) {
            throw new RentalRefused(ListingGaps::summary($details), 422, [
                'missing' => array_column($details, 'code'), 'missing_details' => $details,
            ]);
        }
    }

    private function assertNotSuspendedByOuego(RentalListing $listing): void
    {
        if ($listing->isSuspendedByOuego()) {
            throw new RentalRefused(self::SUSPENDED_BY_OUEGO);
        }
    }

    private function sendToReview(RentalListing $listing): void
    {
        $listing->fill([
            'status' => RentalListing::PENDING_REVIEW,
            'submitted_at' => now(),
            'reviewed_by' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
            'decision_notified_at' => null,
        ])->save();
    }

    /** Change le statut sous verrou, seulement depuis un des statuts attendus. */
    private function transition(RentalListing $listing, array $from, string $refusal, callable $apply): RentalListing
    {
        return DB::transaction(function () use ($listing, $from, $refusal, $apply) {
            $listing = RentalListing::whereKey($listing->id)->lockForUpdate()->firstOrFail();
            if (! in_array($listing->status, $from, true)) {
                throw new RentalRefused($refusal);
            }
            $apply($listing);

            return $listing->fresh();
        });
    }

    /** La checklist appartient au véhicule, mais le chauffeur peut aussi la remplir depuis son annonce. Sans nouvelle validation. */
    private function saveChecklist(?Engin $car, array $data): void
    {
        if (isset($data['safety_checklist'])) {
            $car?->update(['safety_checklist' => SafetyChecklist::normalize($data['safety_checklist'])]);
        }
    }

    private function checkDurations(RentalListing $listing): void
    {
        if ($listing->max_days !== null && $listing->max_days < $listing->min_days) {
            throw new RentalRefused('La durée maximale doit être au moins égale à la durée minimale', 422);
        }
    }

    private function photosChanged(RentalListing $listing, array $photos): bool
    {
        $current = $listing->photos()->get()->map(fn ($photo) => [$photo->url, $photo->position])->all();

        return $current !== array_map(fn ($photo) => [$photo['url'], $photo['position']], array_values($photos));
    }

    private function replacePhotos(RentalListing $listing, array $photos): void
    {
        $listing->photos()->delete();
        foreach (array_values($photos) as $order => $photo) {
            $listing->photos()->create(['url' => $photo['url'], 'position' => $photo['position'], 'sort_order' => $order]);
        }
    }
}
