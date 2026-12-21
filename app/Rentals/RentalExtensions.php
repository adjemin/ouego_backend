<?php

namespace App\Rentals;

use App\Events\RentalStatusUpdated;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentalExtension;
use App\Models\RentalPeriod;
use App\Payments\Exceptions\PaymentProviderUnavailable;
use App\Payments\PaymentGatewayManager;
use App\Rentals\Exceptions\RentalRefused;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Prolongation pendant la location : au prix de l'annonce le jour de la demande, sans nouvelle commission ni
 * livraison. Le chauffeur répond sous 2 h ; les jours demandés restent retenus pendant l'attente. Une fois acceptés,
 * ils suivent la règle des périodes : payés au plus tard la veille de leur premier jour à 18h.
 */
class RentalExtensions
{
    private const RESPONSE_HOURS = 2;

    /** Délai minimal laissé au client pour payer une période créée par une prolongation acceptée tard. */
    private const MIN_PAYMENT_HOURS = 2;

    private const EXCLUSION_VIOLATION = '23P01';

    public function __construct(
        private RentalAvailability $availability,
        private RentalSchedule $schedule,
        private RentalNotifier $notifier,
        private PaymentGatewayManager $gateways,
    ) {
    }

    /** Prix par jour du créneau de la location, selon l'annonce aujourd'hui. */
    public function unitPrice(Rental $rental): int
    {
        $listing = $rental->listing;

        return RentalPricing::quote($listing->day_price, $listing->night_price, $rental->shift, 1, 0, 0, 0)->unitPrice;
    }

    public function request(Rental $rental, Carbon $newEnd, int $expectedAmount): RentalExtension
    {
        $newEnd = $newEnd->copy()->startOfDay();

        $extension = DB::transaction(function () use ($rental, $newEnd, $expectedAmount) {
            // Même verrou que la réservation : une réservation et une prolongation sur ces jours passent l'une après l'autre
            Driver::withTrashed()->whereKey($rental->driver_id)->lockForUpdate()->first();
            $rental = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();

            if ($rental->status !== Rental::ONGOING || now()->gte($rental->endsAt())) {
                throw new RentalRefused("Cette location n'est pas en cours");
            }
            if (! $this->extendable($rental)) {
                throw new RentalRefused('Cette location ne peut plus être prolongée');
            }
            if ($newEnd->lte($rental->end_date)) {
                throw new RentalRefused('La nouvelle date de fin doit être après la fin prévue', 422);
            }
            if ($rental->extensions()->where('status', RentalExtension::PENDING)->exists()) {
                throw new RentalRefused('Une demande de prolongation attend déjà la réponse du chauffeur');
            }
            $listing = $rental->listing;
            if ($listing->max_days !== null && RentalPricing::days($rental->start_date, $newEnd) > $listing->max_days) {
                throw new RentalRefused("Le chauffeur accepte {$listing->max_days} jours au plus");
            }

            $days = RentalPricing::days($rental->end_date->copy()->addDay(), $newEnd);
            $unitPrice = $this->unitPrice($rental);
            $amount = $days * $unitPrice;
            if ($expectedAmount !== $amount) {
                throw new RentalRefused('Le prix a changé', 409, ['amount' => $amount]);
            }
            if ($this->largestPayment($rental, $days, $unitPrice) > $this->onlineLimit()) {
                throw new RentalRefused('Montant trop élevé pour le paiement en ligne : demandez moins de jours');
            }
            if (! $this->availability->isFreeForExtension($rental, $newEnd)) {
                throw new RentalRefused("Le véhicule n'est pas libre à ces dates", 409);
            }

            return $rental->extensions()->create([
                'previous_end_date' => $rental->end_date->toDateString(),
                'new_end_date' => $newEnd->toDateString(),
                'days' => $days,
                'unit_price' => $unitPrice,
                'amount' => $amount,
                'respond_by' => now()->addHours(self::RESPONSE_HOURS)->min($rental->endsAt()),
            ]);
        });

        $this->notifier->extensionRequested($extension);

        return $extension;
    }

    public function accept(RentalExtension $extension, Driver $driver): Rental
    {
        try {
            $rental = DB::transaction(function () use ($extension, $driver) {
                Driver::whereKey($driver->id)->lockForUpdate()->first();
                $rental = Rental::whereKey($extension->rental_id)->where('driver_id', $driver->id)->lockForUpdate()->firstOrFail();
                $extension = $this->pending($extension);
                if ($rental->status !== Rental::ONGOING || ! $rental->end_date->eq($extension->previous_end_date)) {
                    throw new RentalRefused("Cette location n'est plus en cours");
                }
                if (! $this->extendable($rental)) {
                    throw new RentalRefused('Cette location ne peut plus être prolongée');
                }

                $this->addPeriods($rental, $extension);
                RentalSchedule::moveEnd($rental, $extension->new_end_date);
                // La contrainte d'exclusion tranche avec une réservation concurrente
                $rental->save();
                $this->schedule->syncTotals($rental);
                $extension->update(['status' => RentalExtension::ACCEPTED, 'answered_at' => now()]);
                $rental->recordHistory($rental->status, 'driver', $driver->id, "Prolongation jusqu'au {$extension->new_end_date->format('d/m/Y')}");

                return $rental;
            });
        } catch (QueryException $e) {
            throw $e->getCode() === self::EXCLUSION_VIOLATION ? new RentalRefused("Vous n'êtes plus disponible à ces dates", 409) : $e;
        }

        RentalStatusUpdated::dispatch($rental);
        $this->notifier->extensionAnswered($extension->fresh());

        return $rental;
    }

    public function refuse(RentalExtension $extension, Driver $driver): Rental
    {
        return $this->close($extension, RentalExtension::REFUSED, fn (Rental $r) => $r->driver_id === $driver->id);
    }

    public function cancel(RentalExtension $extension, Customer $customer): Rental
    {
        return $this->close($extension, RentalExtension::CANCELLED, fn (Rental $r) => $r->customer_id === $customer->id);
    }

    /** Sans réponse à temps. */
    public function expire(RentalExtension $extension): ?Rental
    {
        if ($extension->respond_by->isFuture()) {
            return null;
        }

        return $this->close($extension, RentalExtension::EXPIRED, fn () => true, allowLate: true);
    }

    private function close(RentalExtension $extension, string $status, callable $owns, bool $allowLate = false): Rental
    {
        $rental = DB::transaction(function () use ($extension, $status, $owns, $allowLate) {
            $rental = Rental::whereKey($extension->rental_id)->lockForUpdate()->firstOrFail();
            if (! $owns($rental)) {
                throw new RentalRefused('Demande introuvable', 404);
            }
            $this->pending($extension, $allowLate)->update(['status' => $status, 'answered_at' => now()]);

            return $rental;
        });

        RentalStatusUpdated::dispatch($rental);
        if ($status !== RentalExtension::CANCELLED) {
            $this->notifier->extensionAnswered($extension->fresh());
        }

        return $rental;
    }

    private function pending(RentalExtension $extension, bool $allowLate = false): RentalExtension
    {
        $extension = RentalExtension::whereKey($extension->id)->lockForUpdate()->firstOrFail();
        if ($extension->status !== RentalExtension::PENDING || (! $allowLate && $extension->respond_by->isPast())) {
            throw new RentalRefused("Cette demande de prolongation n'attend plus de réponse");
        }

        return $extension;
    }

    /**
     * Les jours ajoutés complètent d'abord la dernière période si elle n'est ni payée ni commencée, au même prix et
     * sans paiement en cours ; le reste forme de nouvelles périodes de 7 jours.
     */
    private function addPeriods(Rental $rental, RentalExtension $extension): void
    {
        $from = $extension->previous_end_date->copy()->addDay();
        $last = $rental->periods()->where('status', '!=', RentalPeriod::CANCELLED)->reorder('sequence', 'desc')->lockForUpdate()->first();

        if ($this->canGrow($last, $extension->unit_price)) {
            $added = min(RentalMarketplace::PERIOD_DAYS - $last->days, $extension->days);
            $last->end_date = $last->end_date->copy()->addDays($added);
            $last->days += $added;
            $last->rental_amount += $added * $extension->unit_price;
            $last->amount += $added * $extension->unit_price;
            $last->save();
            Invoice::whereKey($last->invoice_id)->update([
                'subtotal' => $last->rental_amount,
                'total' => $last->amount,
                'driver_due' => $last->amount - $last->commission_amount,
            ]);
            $from = $last->end_date->copy()->addDay();
        }
        if ($from->gt($extension->new_end_date)) {
            return;
        }

        $sequence = (int) $rental->periods()->max('sequence') + 1;
        $periods = $this->schedule->createPeriods($rental, $from, $extension->new_end_date, $extension->unit_price, $sequence, false);
        $first = $periods->first();
        // Acceptée tard : le client garde au moins 2 h pour payer, sans dépasser le premier jour
        // Créneau de nuit : la première nuit commence le soir, une acceptation après minuit reste payable
        $cap = $rental->shift === Rental::SHIFT_DAY
            ? $first->start_date->copy()->startOfDay()
            : $first->start_date->copy()->setTime(RentalSchedule::DUE_HOUR, 0);
        $first->update(['due_at' => $first->due_at->max(now()->addHours(self::MIN_PAYMENT_HOURS))->min($cap)]);
    }

    /**
     * Ni arrêtée ni écourtée faute de paiement : les jours remboursés ou annulés ne se reprennent pas, sinon le
     * chauffeur serait payé deux fois et les nouvelles périodes suivraient une période annulée, impayable.
     */
    private function extendable(Rental $rental): bool
    {
        return $rental->stop_day === null && ! $rental->periods()->where('status', RentalPeriod::CANCELLED)->exists();
    }

    /** À l'arrêt, une prolongation en attente est annulée. */
    public function cancelPending(Rental $rental): void
    {
        $rental->extensions()->where('status', RentalExtension::PENDING)
            ->update(['status' => RentalExtension::CANCELLED, 'answered_at' => now()]);
    }

    private function canGrow(?RentalPeriod $last, int $unitPrice): bool
    {
        return $last !== null
            && $last->status === RentalPeriod::UNPAID
            && $last->start_date->isAfter(today())
            && $last->days < RentalMarketplace::PERIOD_DAYS
            && $last->unit_price === $unitPrice
            // Un paiement déjà lancé, même expiré, peut encore réussir à l'ancien montant
            && ! Payment::where('invoice_id', $last->invoice_id)->exists();
    }

    /** Plus gros paiement que la prolongation créera, la dernière période complétée comprise. */
    private function largestPayment(Rental $rental, int $days, int $unitPrice): int
    {
        $last = $rental->periods()->where('status', '!=', RentalPeriod::CANCELLED)->reorder('sequence', 'desc')->first();
        if ($this->canGrow($last, $unitPrice)) {
            $added = min(RentalMarketplace::PERIOD_DAYS - $last->days, $days);

            return max($last->amount + $added * $unitPrice, min(RentalMarketplace::PERIOD_DAYS, $days - $added) * $unitPrice);
        }

        return min(RentalMarketplace::PERIOD_DAYS, $days) * $unitPrice;
    }

    private function onlineLimit(): int
    {
        try {
            return $this->gateways->active()->maxAmount();
        } catch (PaymentProviderUnavailable) {
            return 0;
        }
    }
}
