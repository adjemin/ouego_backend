<?php

namespace App\Rentals;

use App\Models\Rental;
use App\Models\RentalPhoto;
use App\Rentals\Exceptions\RentalRefused;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** De la livraison du véhicule à son retour, avec les photos d'état des lieux. */
class RentalFulfilment
{
    /** Sans retour déclaré, la location se termine seule après ce délai. */
    public const UNDECLARED_RETURN_HOURS = 24;

    private const PAYOUT_DELAY_HOURS = 24;

    public function __construct(private RentalPayouts $payouts, private RentalNotifier $notifier)
    {
    }

    /** @param list<string> $photoUrls */
    public function deliver(Rental $rental, array $photoUrls): Rental
    {
        $rental = $this->locked($rental, function (Rental $rental) use ($photoUrls) {
            $this->assertStatus($rental, [Rental::CONFIRMED], 'Cette réservation ne peut pas être livrée');
            if (now()->lt($rental->start_date)) {
                throw new RentalRefused('La livraison se déclare à partir du premier jour de location');
            }
            if (now()->gte($rental->deliveryDeadline())) {
                throw new RentalRefused('Le délai pour déclarer la livraison est dépassé');
            }

            $rental->fill(['status' => Rental::ONGOING, 'delivered_at' => now()])->save();
            $this->addPhotos($rental, RentalPhoto::DELIVERY, $photoUrls);
            $rental->recordHistory(Rental::ONGOING, 'driver', $rental->driver_id);
        });
        $this->notifier->statusChanged($rental);

        return $rental;
    }

    /** Un second appel garde la première date. */
    public function confirmReception(Rental $rental): Rental
    {
        return $this->locked($rental, function (Rental $rental) {
            $this->assertStatus($rental, [Rental::ONGOING, Rental::FINISHED, Rental::CLOSED], "Le véhicule n'est pas encore livré");
            $rental->fill(['received_at' => $rental->received_at ?? now()])->save();
        });
    }

    /** @param list<string> $photoUrls */
    public function returnVehicle(Rental $rental, array $photoUrls): Rental
    {
        $rental = $this->locked($rental, function (Rental $rental) use ($photoUrls) {
            $this->assertStatus($rental, [Rental::ONGOING], "Cette location n'est pas en cours");
            if (now()->lt($rental->end_date)) {
                throw new RentalRefused('Le retour se déclare à partir du dernier jour de location');
            }

            $rental->returned_at = now();
            $this->addPhotos($rental, RentalPhoto::RETURN, $photoUrls);
            $this->finish($rental, 'driver', $rental->driver_id);
        });
        $this->notifier->statusChanged($rental);

        return $rental;
    }

    /** Retour jamais déclaré : la location se termine et le versement est programmé. */
    public function finishAutomatically(Rental $rental): Rental
    {
        $rental = $this->locked($rental, function (Rental $rental) {
            $this->assertStatus($rental, [Rental::ONGOING], "Cette location n'est pas en cours");
            $this->finish($rental, 'system', null, 'Retour non déclaré');
        });
        $this->notifier->statusChanged($rental);

        return $rental;
    }

    /** La commission couvre tout le prix : aucun versement ne clôturera la location. Même délai, pour le support. */
    public function closeWithoutPayout(Rental $rental): Rental
    {
        return $this->locked($rental, function (Rental $rental) {
            $this->assertStatus($rental, [Rental::FINISHED], "La location n'est pas terminée");
            if ($rental->payouts()->exists() || now()->lt($this->payoutDueAt($rental))) {
                return;
            }
            $rental->update(['status' => Rental::CLOSED]);
            $rental->recordHistory(Rental::CLOSED, 'system', null, 'Aucun versement dû');
        });
    }

    /** Véhicule prêt plus tôt que prévu : il redevient réservable dès aujourd'hui. */
    public function markReady(Rental $rental): Rental
    {
        return $this->locked($rental, function (Rental $rental) {
            $this->assertStatus($rental, [Rental::FINISHED, Rental::CLOSED], "La location n'est pas terminée");
            $rental->blocked_until = Carbon::yesterday()->max($rental->end_date)->min($rental->blocked_until);
            $rental->save();
        });
    }

    private function finish(Rental $rental, string $actor, ?int $actorId, ?string $reason = null): void
    {
        $rental->fill(['status' => Rental::FINISHED, 'finished_at' => now()])->save();
        $rental->recordHistory(Rental::FINISHED, $actor, $actorId, $reason);
        $this->payouts->schedule($rental, $rental->driver_amount, $this->payoutDueAt($rental));
    }

    private function payoutDueAt(Rental $rental): Carbon
    {
        return $rental->endsAt()->max($rental->finished_at)->addHours(self::PAYOUT_DELAY_HOURS);
    }

    private function addPhotos(Rental $rental, string $kind, array $urls): void
    {
        $rental->photos()->createMany(array_map(fn (string $url) => ['kind' => $kind, 'url' => $url], $urls));
    }

    private function assertStatus(Rental $rental, array $allowed, string $refusal): void
    {
        if (! in_array($rental->status, $allowed, true)) {
            throw new RentalRefused($refusal);
        }
    }

    private function locked(Rental $rental, callable $change): Rental
    {
        return DB::transaction(function () use ($rental, $change) {
            $rental = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            $change($rental);

            return $rental;
        });
    }
}
