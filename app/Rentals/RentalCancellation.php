<?php

namespace App\Rentals;

use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Rental;
use App\Payments\PaymentService;
use App\Rentals\Exceptions\RentalRefused;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Annulation avant la livraison : barème, dates libérées, remboursement du client, part ou pénalité du chauffeur. */
class RentalCancellation
{
    private const CANCELLABLE = [Rental::PAYMENT_PENDING, Rental::REQUESTED, Rental::CONFIRMED];

    /** Jusqu'à ce délai avant le début, le client est remboursé en entier. */
    private const FREE_HOURS = 48;

    /** Part de la location gardée ensuite, en %. La livraison est toujours rendue. */
    private const KEPT_PERCENT = 30;

    private const DEMOTION_DAYS = 30;

    public function __construct(
        private PaymentService $payments,
        private RentalPayouts $payouts,
        private RentalNotifier $notifier,
    ) {
    }

    /**
     * @param  string  $actor  customer|driver|system|admin
     * @return array{refund: int, driver: int, penalty: int}
     */
    public function terms(Rental $rental, string $actor, Carbon $at): array
    {
        $full = ['refund' => $rental->total_amount, 'driver' => 0, 'penalty' => 0];

        if ($rental->status === Rental::PAYMENT_PENDING) {
            return ['refund' => 0] + $full;
        }
        if ($rental->status !== Rental::CONFIRMED) {
            return $full;
        }
        if ($actor === 'driver') {
            return ['penalty' => RentalMarketplace::cancelPenalty()] + $full;
        }

        $start = $rental->start_date->copy()->startOfDay();
        $early = $at->lt($start->copy()->subHours(self::FREE_HOURS));
        // Le premier jour est passé sans livraison : le client n'y est pour rien
        $neverDelivered = $at->gte($start->copy()->addDay());
        if ($actor !== 'customer' || $early || $neverDelivered) {
            return $full;
        }

        $kept = intdiv($rental->rental_amount * self::KEPT_PERCENT, 100);

        return [
            'refund' => $rental->total_amount - $kept,
            'driver' => max(0, $kept - $rental->commission_amount),
            'penalty' => 0,
        ];
    }

    /** Ce que le client récupère s'il annule maintenant ; null si l'annulation n'est plus possible. */
    public function customerRefund(Rental $rental): ?int
    {
        return in_array($rental->status, self::CANCELLABLE, true)
            ? $this->collectable($rental, $this->terms($rental, 'customer', now())['refund'])
            : null;
    }

    /** @param  int|null  $expectedRefund  montant vu par le client : s'il a changé, rien n'est annulé */
    public function cancel(Rental $rental, string $actor, ?int $actorId, string $reason, ?int $expectedRefund = null): Rental
    {
        return $this->close($rental, $actor, $actorId, $reason, function (Rental $locked) use ($rental, $actor, $expectedRefund) {
            if (in_array($locked->status, [Rental::ONGOING, Rental::FINISHED], true)) {
                throw new RentalRefused('Le véhicule est déjà livré : contactez le support');
            }
            // Une échéance dépassée ne vaut que pour le statut constaté : payée ou acceptée entre-temps, la réservation reste
            if (! in_array($locked->status, self::CANCELLABLE, true) || ($actor === 'system' && $locked->status !== $rental->status)) {
                throw new RentalRefused('Cette réservation ne peut plus être annulée');
            }
            if ($expectedRefund !== null && $expectedRefund !== $refund = $this->customerRefund($locked)) {
                throw new RentalRefused('Le montant remboursé a changé', 409, ['cancellation_refund' => $refund]);
            }
        });
    }

    public function refuse(Rental $rental, Driver $driver): Rental
    {
        return $this->close($rental, 'driver', $driver->id, 'Refusée par le chauffeur', function (Rental $locked) {
            if ($locked->status !== Rental::REQUESTED) {
                throw new RentalRefused("Cette demande n'attend plus de réponse");
            }
        });
    }

    private function close(Rental $rental, string $actor, ?int $actorId, string $reason, callable $check): Rental
    {
        $rental = DB::transaction(function () use ($rental, $actor, $actorId, $reason, $check) {
            $driver = Driver::withTrashed()->whereKey($rental->driver_id)->lockForUpdate()->first();
            $locked = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            $check($locked);

            $terms = $this->terms($locked, $actor, now());
            $wasConfirmed = $locked->status === Rental::CONFIRMED;

            $locked->fill([
                'status' => Rental::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $actor,
                'cancel_reason' => $reason,
                'refund_amount' => $this->collectable($locked, $terms['refund']),
            ])->save();
            $locked->recordHistory(Rental::CANCELLED, $actor, $actorId, $reason);

            $this->payouts->schedule($locked, $terms['driver'], now()->addDay());
            if ($actor === 'driver' && $wasConfirmed) {
                if ($terms['penalty'] > 0) {
                    $driver->debitBalance($terms['penalty'], null, $locked->id);
                }
                $locked->listing()->update(['demoted_until' => now()->addDays(self::DEMOTION_DAYS)]);
            }

            return $locked;
        });

        $this->refundIfDue($rental);
        $this->notifier->statusChanged($rental);

        return $rental;
    }

    /** Jamais plus que la somme encaissée. */
    private function collectable(Rental $rental, int $amount): int
    {
        return min($amount, (int) $rental->payment?->amount);
    }

    /**
     * Rembourse ce que la réservation annulée doit au client, sans dépasser la somme encaissée. Idempotent :
     * un paiement n'a qu'un remboursement. À appeler après le commit, jamais sous le verrou de la réservation.
     */
    public function refundIfDue(Rental $rental): ?PaymentRefund
    {
        $rental = $rental->fresh();
        $payment = $rental->payment_id ? Payment::find($rental->payment_id) : null;
        $amount = min((int) $rental->refund_amount, (int) $payment?->amount);
        if ($amount <= 0) {
            return null;
        }

        $refund = $this->payments->refundPayment($payment, null, $amount);

        if ($amount === (int) $payment->amount) {
            Invoice::whereKey($payment->invoice_id)->update(['status' => Invoice::REFUNDED]);
        }

        return $refund;
    }
}
