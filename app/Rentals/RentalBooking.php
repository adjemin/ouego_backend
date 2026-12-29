<?php

namespace App\Rentals;

use App\Models\Customer;
use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\RentalPeriod;
use App\Payments\PaymentGatewayManager;
use App\Payments\PaymentService;
use App\Payments\PhoneNumber;
use App\Rentals\Exceptions\RentalRefused;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * De la demande du client à la réponse du chauffeur. Les prix sont toujours recalculés ici.
 */
class RentalBooking
{
    private const PAYMENT_MINUTES = 30;

    private const RESPONSE_HOURS = 2;

    private const MAX_AWAITING = 3;

    /** SQLSTATE d'une contrainte d'exclusion : dates prises. */
    private const EXCLUSION_VIOLATION = '23P01';

    public function __construct(
        private RentalAvailability $availability,
        private RentalNotifier $notifier,
        private RentalCancellation $cancellation,
        private PaymentService $payments,
        private PaymentGatewayManager $gateways,
        private RentalSchedule $schedule,
    ) {
    }

    /**
     * @param  array{start_date: string, end_date: string, shift: string, start_time: string, site_address: string,
     *     latitude: float, longitude: float, accept_driver_expenses?: bool, expected_total: int, listing_revision: int}  $data
     *
     * @throws RentalRefused
     * @throws \App\Payments\Exceptions\PaymentProviderUnavailable
     */
    public function create(Customer $customer, RentalListing $listing, array $data): Rental
    {
        $start = Carbon::parse($data['start_date']);
        $end = Carbon::parse($data['end_date']);
        [$latitude, $longitude] = [(float) $data['latitude'], (float) $data['longitude']];

        if ((int) $data['listing_revision'] !== $listing->revision) {
            throw $this->listingChanged();
        }
        if ($start->copy()->setTimeFromTimeString($data['start_time'])->isPast()) {
            throw new RentalRefused("Cette heure d'ouverture est déjà passée : choisissez une heure plus tard ou un autre jour", 422);
        }
        $this->assertBookable($customer, $listing, $data['shift'], RentalPricing::days($start, $end), $latitude, $longitude);

        // Google est appelé avant la transaction : aucun verrou n'attend le réseau
        $offer = RentalOffer::for($listing, $start, $end, $data['shift'], $latitude, $longitude);
        $this->assertOffer($offer, $data);

        try {
            return DB::transaction(function () use ($customer, $listing, $data, $start, $end, $offer) {
                Driver::whereKey($listing->driver_id)->lockForUpdate()->first();
                Customer::whereKey($customer->id)->lockForUpdate()->first();

                // L'offre a été calculée sur cette version de l'annonce
                $current = RentalListing::visible()->whereKey($listing->id)->sharedLock()->first();
                if ($current?->revision !== $listing->revision) {
                    throw $this->listingChanged();
                }
                if (Rental::where('customer_id', $customer->id)->whereIn('status', Rental::AWAITING)->count() >= self::MAX_AWAITING) {
                    throw new RentalRefused('Vous avez déjà 3 demandes en attente');
                }
                if (! $this->availability->isFree($current, $start, $end)) {
                    throw $this->unavailable();
                }

                return $this->store($customer, $current, $data, $start, $end, $offer);
            });
        } catch (QueryException $e) {
            throw $e->getCode() === self::EXCLUSION_VIOLATION ? $this->unavailable() : $e;
        }
    }

    /**
     * @throws RentalRefused
     * @throws \App\Payments\Exceptions\PaymentProviderUnavailable
     * @throws \App\Payments\Exceptions\PaymentRefused
     * @throws \App\Payments\Exceptions\GatewayException
     */
    public function pay(Rental $rental, string $method): Payment
    {
        if ($rental->status !== Rental::PAYMENT_PENDING) {
            throw new RentalRefused('Cette réservation ne peut plus être payée');
        }
        if ($rental->payment_expires_at->isPast() || $this->firstDayIsOver($rental)) {
            throw new RentalRefused('Le délai de paiement est dépassé');
        }

        return $this->payments->start($rental->invoice, $rental->customer_id, $method, 'customers');
    }

    /**
     * Paiement confirmé, sous les verrous du paiement et de la facture. Renvoie ce qui reste à faire après le commit :
     * prévenir le chauffeur, ou rembourser si la réservation ne peut plus avoir lieu.
     */
    public function onPaid(Invoice $invoice, Payment $payment): ?Closure
    {
        $period = $invoice->rental_period_id ? RentalPeriod::find($invoice->rental_period_id) : null;
        if ($period && $period->sequence > 1) {
            return app(RentalPeriods::class)->onPaid($period, $payment);
        }

        $rental = Rental::whereKey($invoice->rental_id)->lockForUpdate()->first();
        if (! $rental) {
            Log::critical('Paiement réussi sur une facture sans location', ['payment_id' => $payment->id, 'invoice_id' => $invoice->id]);

            return null;
        }

        $rental->payment_id = $payment->id;
        $first = $rental->periods()->where('sequence', 1)->lockForUpdate()->first();
        $first?->fill(['payment_id' => $payment->id]);

        if ($rental->status === Rental::CANCELLED) {
            $rental->fill(['refund_amount' => (int) $payment->amount])->save();
            $first?->fill(['refund_amount' => (int) $payment->amount])->save();

            return fn () => $this->cancellation->refundIfDue($rental);
        }

        if ($this->firstDayIsOver($rental)) {
            $reason = 'Paiement reçu après le premier jour';
            $rental->fill([
                'status' => Rental::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => 'system',
                'cancel_reason' => $reason,
                'refund_amount' => (int) $payment->amount,
            ])->save();
            $first?->fill(['status' => RentalPeriod::CANCELLED, 'refund_amount' => (int) $payment->amount])->save();
            $rental->recordHistory(Rental::CANCELLED, 'system', null, $reason);

            return function () use ($rental) {
                $this->cancellation->refundIfDue($rental);
                $this->notifier->statusChanged($rental);
            };
        }

        $first?->fill(['status' => RentalPeriod::PAID])->save();
        $rental->fill([
            'status' => Rental::REQUESTED,
            // Le chauffeur répond au plus tard à la fin du premier jour
            'respond_by' => now()->addHours(self::RESPONSE_HOURS)->min($rental->start_date->copy()->endOfDay()),
        ])->save();
        $rental->recordHistory(Rental::REQUESTED, 'customer', $rental->customer_id);

        return fn () => $this->notifier->statusChanged($rental);
    }

    /** Le propriétaire accepte ; il peut désigner un autre conducteur. */
    public function accept(Rental $rental, Driver $driver, ?string $designatedName, ?string $designatedPhone): Rental
    {
        $rental = DB::transaction(function () use ($rental, $driver, $designatedName, $designatedPhone) {
            Driver::whereKey($driver->id)->lockForUpdate()->first();
            $rental = Rental::whereKey($rental->id)->where('driver_id', $driver->id)->lockForUpdate()->first()
                ?? throw new RentalRefused('Réservation introuvable', 404);

            if ($rental->status !== Rental::REQUESTED) {
                throw new RentalRefused("Cette demande n'attend plus de réponse");
            }
            if ($rental->respond_by->isPast()) {
                throw new RentalRefused('Le délai de réponse est dépassé');
            }
            if (! $this->availability->isFree($rental->listing, $rental->start_date, $rental->end_date, $rental->id, $designatedPhone === null)) {
                throw new RentalRefused("Vous n'êtes plus disponible à ces dates", 409);
            }

            $rental->fill([
                'status' => Rental::CONFIRMED,
                'confirmed_at' => now(),
                'designated_driver_name' => $designatedName,
                'designated_driver_phone' => $designatedPhone ? PhoneNumber::normalizeCi($designatedPhone) : null,
            ])->save();
            $rental->recordHistory(Rental::CONFIRMED, 'driver', $driver->id);

            return $rental;
        });

        $this->notifier->statusChanged($rental);

        return $rental;
    }

    /**
     * Change le conducteur d'une réservation acceptée. Sans conducteur, le propriétaire conduit lui-même : il doit
     * être libre sur toute la période.
     */
    public function designateDriver(Rental $rental, Driver $driver, ?string $name, ?string $phone): Rental
    {
        try {
            $rental = DB::transaction(function () use ($rental, $driver, $name, $phone) {
                Driver::whereKey($driver->id)->lockForUpdate()->first();
                $rental = Rental::whereKey($rental->id)->where('driver_id', $driver->id)->lockForUpdate()->first()
                    ?? throw new RentalRefused('Réservation introuvable', 404);

                if (! in_array($rental->status, [Rental::CONFIRMED, Rental::ONGOING], true)) {
                    throw new RentalRefused('Le conducteur ne peut être changé que sur une réservation acceptée et non terminée');
                }
                if ($phone === null && ! $rental->isDrivenByOwner()
                    && ! $this->availability->isFree($rental->listing, $rental->start_date, $rental->end_date, $rental->id)) {
                    throw $this->ownerBusy();
                }

                $rental->fill([
                    'designated_driver_name' => $name,
                    'designated_driver_phone' => $phone ? PhoneNumber::normalizeCi($phone) : null,
                ])->save();

                return $rental;
            });
        } catch (QueryException $e) {
            throw $e->getCode() === self::EXCLUSION_VIOLATION ? $this->ownerBusy() : $e;
        }

        if ($rental->wasChanged(['designated_driver_name', 'designated_driver_phone'])) {
            $this->notifier->driverChanged($rental);
        }

        return $rental;
    }

    private function assertBookable(Customer $customer, RentalListing $listing, string $shift, int $days, float $latitude, float $longitude): void
    {
        if ($this->samePhone($customer->phone, $listing->driver?->phone)) {
            throw new RentalRefused('Vous ne pouvez pas réserver votre propre véhicule');
        }
        if (! $listing->acceptsShift($shift)) {
            throw new RentalRefused('Ce véhicule ne se loue que de jour');
        }
        if (! $listing->acceptsDuration($days)) {
            throw new RentalRefused("Cette durée n'est pas acceptée par le chauffeur");
        }
        if (! RentalListing::whereKey($listing->id)->withinReach($latitude, $longitude)->exists()) {
            throw new RentalRefused('Le chantier est trop loin pour ce véhicule');
        }
        // Lève PaymentProviderUnavailable : inutile de bloquer des dates qui ne pourraient pas être payées
        $this->gateways->active();
    }

    private function assertOffer(RentalOffer $offer, array $data): void
    {
        if ($offer->quote === null) {
            throw new RentalRefused('Le prix ne peut pas être calculé pour le moment, veuillez réessayer', 503);
        }
        if (! $offer->isPayableOnline) {
            throw new RentalRefused('Montant trop élevé pour le paiement en ligne : réduisez la durée');
        }
        if ((int) $data['expected_total'] !== $offer->quote->totalAmount) {
            throw new RentalRefused('Le prix a changé', 409, ['total_amount' => $offer->quote->totalAmount]);
        }
        if ($offer->isOutOfCity && empty($data['accept_driver_expenses'])) {
            throw new RentalRefused('Vous devez accepter de payer la nourriture et le logement du chauffeur');
        }
    }

    private function store(Customer $customer, RentalListing $listing, array $data, Carbon $start, Carbon $end, RentalOffer $offer): Rental
    {
        $rental = Rental::create($offer->quote->toArray() + [
            'reference' => Rental::generateReference(),
            'rental_listing_id' => $listing->id,
            'engin_id' => $listing->engin_id,
            'driver_id' => $listing->driver_id,
            'customer_id' => $customer->id,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'blocked_until' => $end->copy()->addDays($listing->turnaround_days)->toDateString(),
            'shift' => $data['shift'],
            'start_time' => $data['start_time'],
            'site_address' => $data['site_address'],
            'site_latitude' => $data['latitude'],
            'site_longitude' => $data['longitude'],
            'site_city' => $offer->siteCity,
            'conditions_snapshot' => $listing->currentConditions(),
            'cancellation_policy' => CancellationPolicy::current(),
            'is_out_of_city' => $offer->isOutOfCity,
            'driver_expenses_per_day' => $offer->driverExpensesPerDay,
            'status' => Rental::PAYMENT_PENDING,
            'payment_expires_at' => now()->addMinutes(self::PAYMENT_MINUTES),
        ]);
        $rental->recordHistory(Rental::PAYMENT_PENDING, 'customer', $customer->id);

        $this->schedule->createPeriods($rental, $start, $end, $rental->unit_price, 1, true);

        return $rental->fresh();
    }

    private function firstDayIsOver(Rental $rental): bool
    {
        return now()->gt($rental->start_date->copy()->endOfDay());
    }

    private function samePhone(?string $a, ?string $b): bool
    {
        $normalize = fn (?string $phone) => PhoneNumber::normalizeCi((string) $phone) ?? preg_replace('/\D/', '', (string) $phone);

        return $normalize($a) !== '' && $normalize($a) === $normalize($b);
    }

    private function listingChanged(): RentalRefused
    {
        return new RentalRefused("L'annonce vient d'être modifiée, ouvrez-la à nouveau", 409);
    }

    private function ownerBusy(): RentalRefused
    {
        return new RentalRefused('Vous êtes déjà occupé à ces dates : gardez un conducteur désigné', 409);
    }

    private function unavailable(): RentalRefused
    {
        return new RentalRefused("Ce véhicule n'est plus disponible à ces dates", 409);
    }
}
