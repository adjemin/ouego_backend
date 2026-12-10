<?php

namespace App\Rentals;

use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Rental;
use App\Models\RentalPeriod;
use App\Payments\PaymentService;
use App\Rentals\Exceptions\RentalRefused;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Annulation avant la livraison : barème, dates libérées, remboursement du client, part ou pénalité du chauffeur. */
class RentalCancellation
{
    private const CANCELLABLE = [Rental::PAYMENT_PENDING, Rental::REQUESTED, Rental::CONFIRMED];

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
        $periods = $rental->periods()->get();
        // Tout ce qui a été payé : la période 1 et les suivantes payées d'avance
        $full = ['refund' => (int) $periods->where('status', RentalPeriod::PAID)->sum('amount'), 'driver' => 0, 'penalty' => 0];

        if ($rental->status === Rental::PAYMENT_PENDING) {
            return ['refund' => 0] + $full;
        }
        if ($rental->status !== Rental::CONFIRMED) {
            return $full;
        }
        if ($actor === 'driver') {
            return ['penalty' => RentalMarketplace::cancelPenalty()] + $full;
        }

        $policy = $rental->cancellation_policy ?? CancellationPolicy::STANDARD;
        $start = $rental->start_date->copy()->startOfDay();
        $early = $at->lt($start->copy()->subHours(CancellationPolicy::freeHours($policy)));
        // Le premier jour est passé sans livraison : le client n'y est pour rien
        $neverDelivered = $at->gte($start->copy()->addDay());
        if ($actor !== 'customer' || $early || $neverDelivered) {
            return $full;
        }

        // Le pourcentage gardé porte sur la location de la période 1 (les 7 premiers jours au plus)
        $first = $periods->firstWhere('sequence', 1);
        $kept = intdiv(($first?->rental_amount ?? $rental->rental_amount) * CancellationPolicy::keptPercent($policy), 100);

        return [
            'refund' => $full['refund'] - $kept,
            'driver' => max(0, $kept - $rental->commission_amount),
            'penalty' => 0,
        ];
    }

    /** Ce que le client récupère s'il annule maintenant ; null si l'annulation n'est plus possible. */
    public function customerRefund(Rental $rental): ?int
    {
        return in_array($rental->status, self::CANCELLABLE, true)
            ? array_sum($this->refunds($rental, $this->terms($rental, 'customer', now())['refund']))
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

            $refunds = $this->refunds($locked, $terms['refund']);
            foreach ($locked->periods()->lockForUpdate()->get() as $period) {
                $period->fill([
                    // Une période annulée peut devoir le remboursement d'un paiement arrivé tard
                    'refund_amount' => $refunds[$period->id] ?? ($period->status === RentalPeriod::CANCELLED ? $period->refund_amount : 0),
                    'status' => $period->status === RentalPeriod::UNPAID ? RentalPeriod::CANCELLED : $period->status,
                ])->save();
            }
            $locked->fill([
                'status' => Rental::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $actor,
                'cancel_reason' => $reason,
                'refund_amount' => array_sum($refunds),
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

    /**
     * Un dashboard qui ne connaît pas l'échéancier n'écrit que rentals.refund_amount : le montant est réparti sur les
     * périodes payées, une seule fois (sans effet si une période porte déjà un remboursement).
     */
    private function spreadRentalRefund(Rental $rental): void
    {
        DB::transaction(function () use ($rental) {
            $locked = Rental::whereKey($rental->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== Rental::CANCELLED || $locked->refund_amount <= 0
                || $locked->periods()->where('refund_amount', '>', 0)->exists()) {
                return;
            }
            foreach ($this->refunds($locked, $locked->refund_amount) as $periodId => $amount) {
                RentalPeriod::whereKey($periodId)->update(['refund_amount' => $amount]);
            }
        });
    }

    /**
     * Répartit un remboursement total sur les paiements des périodes, de la dernière à la première, chacun plafonné à
     * la somme encaissée : la retenue éventuelle porte donc sur la période 1.
     *
     * @return array<int, int> montant par identifiant de période
     */
    public function refunds(Rental $rental, int $total): array
    {
        $paid = $rental->periods()->where('status', RentalPeriod::PAID)->whereNotNull('payment_id')
            ->with('payment')->reorder('sequence', 'desc')->get();

        $refunds = [];
        foreach ($paid as $period) {
            $amount = max(0, min($total, $period->amount, (int) $period->payment?->amount));
            $refunds[$period->id] = $amount;
            $total -= min($total, $period->amount);
        }

        return $refunds;
    }

    /**
     * Rembourse ce que chaque période doit au client, sans dépasser la somme encaissée sur son paiement.
     * Idempotent : un paiement n'a qu'un remboursement. À appeler après le commit, jamais sous le verrou de la
     * réservation.
     *
     * @return list<PaymentRefund>
     */
    public function refundIfDue(Rental $rental): array
    {
        $this->spreadRentalRefund($rental);

        $refunds = [];
        foreach ($rental->periods()->whereNotNull('payment_id')->where('refund_amount', '>', 0)->get() as $period) {
            $payment = Payment::find($period->payment_id);
            $amount = min($period->refund_amount, (int) $payment?->amount);
            if ($amount <= 0) {
                continue;
            }

            $refunds[] = $this->payments->refundPayment($payment, null, $amount);
            if ($amount === (int) $payment->amount) {
                Invoice::whereKey($payment->invoice_id)->update(['status' => Invoice::REFUNDED]);
            }
        }

        return $refunds;
    }
}
