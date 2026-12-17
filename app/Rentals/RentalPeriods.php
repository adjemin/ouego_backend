<?php

namespace App\Rentals;

use App\Events\RentalStatusUpdated;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentalPeriod;
use App\Payments\PaymentService;
use App\Rentals\Exceptions\RentalRefused;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Paiement des périodes suivantes d'une longue location. La période 1 se paie avec la réservation. */
class RentalPeriods
{
    public function __construct(
        private PaymentService $payments,
        private RentalNotifier $notifier,
        private RentalSchedule $schedule,
    ) {
    }

    /**
     * Date limite passée sans paiement : la location se termine au dernier jour payé. Cette période et les suivantes
     * sont annulées et leurs jours libérés ; le chauffeur ramène le véhicule (retour déjà payé).
     */
    public function endUnpaid(RentalPeriod $period): ?Rental
    {
        $rental = DB::transaction(function () use ($period) {
            $rental = Rental::whereKey($period->rental_id)->lockForUpdate()->firstOrFail();
            $period = RentalPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();
            if ($period->status !== RentalPeriod::UNPAID || $period->sequence === 1 || $period->due_at->isFuture()
                || ! in_array($rental->status, [Rental::CONFIRMED, Rental::ONGOING], true)) {
                return null;
            }

            $rental->periods()->where('sequence', '>=', $period->sequence)->where('status', RentalPeriod::UNPAID)
                ->update(['status' => RentalPeriod::CANCELLED]);
            RentalSchedule::moveEnd($rental, $period->start_date->copy()->subDay());
            $this->schedule->syncTotals($rental);
            $rental->recordHistory($rental->status, 'system', null, 'Période impayée');

            return $rental;
        });

        if ($rental) {
            RentalStatusUpdated::dispatch($rental);
            $this->notifier->endedUnpaid($rental);
        }

        return $rental;
    }

    /**
     * Une période se paie dès que la précédente est payée, au plus tard à sa date limite.
     *
     * @throws RentalRefused
     * @throws \App\Payments\Exceptions\PaymentProviderUnavailable
     * @throws \App\Payments\Exceptions\PaymentRefused
     * @throws \App\Payments\Exceptions\GatewayException
     */
    /**
     * Le client peut-il payer cette période maintenant ? Mêmes règles que pay().
     *
     * @param  Collection<int, RentalPeriod>  $periods  toutes les périodes de la location
     */
    public function isPayable(Rental $rental, RentalPeriod $period, Collection $periods): bool
    {
        if ($period->status !== RentalPeriod::UNPAID) {
            return false;
        }
        if ($period->sequence === 1) {
            return $rental->status === Rental::PAYMENT_PENDING && $rental->payment_expires_at?->isFuture();
        }

        return in_array($rental->status, [Rental::CONFIRMED, Rental::ONGOING], true)
            && $periods->firstWhere('sequence', $period->sequence - 1)?->status === RentalPeriod::PAID
            && $period->due_at->isFuture();
    }

    public function pay(Rental $rental, int $sequence, string $method): Payment
    {
        $period = $rental->periods()->where('sequence', $sequence)->first()
            ?? throw new RentalRefused('Période introuvable', 404);

        if ($period->status === RentalPeriod::PAID) {
            throw new RentalRefused('Cette période est déjà payée');
        }
        if ($sequence === 1) {
            return app(RentalBooking::class)->pay($rental, $method);
        }
        if ($period->status !== RentalPeriod::UNPAID || ! in_array($rental->status, [Rental::CONFIRMED, Rental::ONGOING], true)) {
            throw new RentalRefused('Cette période ne peut plus être payée');
        }
        if ($rental->periods()->where('sequence', $sequence - 1)->value('status') !== RentalPeriod::PAID) {
            throw new RentalRefused("Payez d'abord la période précédente");
        }
        if ($period->due_at->isPast()) {
            throw new RentalRefused('Le délai de paiement est dépassé');
        }

        return $this->payments->start($period->invoice, $rental->customer_id, $method, 'customers');
    }

    /**
     * Paiement confirmé d'une période suivante, sous les verrous du paiement et de la facture. Une période annulée
     * entre-temps (location arrêtée ou terminée) est remboursée en entier.
     */
    public function onPaid(RentalPeriod $period, Payment $payment): ?Closure
    {
        Rental::whereKey($period->rental_id)->lockForUpdate()->first();
        $period = RentalPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();

        // Paiement lancé avant que la période ne grandisse : remboursé tel quel, la période reste à payer
        if ($period->status === RentalPeriod::UNPAID && (int) $payment->amount < $this->payments->chargedAmount($period->amount)) {
            Log::warning('Location : paiement inférieur au montant de la période, remboursé', ['rental_period_id' => $period->id, 'payment_id' => $payment->id]);

            Invoice::whereKey($payment->invoice_id)->update(['status' => Invoice::UNPAID, 'is_paid_by_customer' => false]);

            return fn () => $this->payments->refundPayment($payment, null);
        }

        $period->payment_id = $payment->id;

        // Période annulée entre-temps : remboursée en entier
        if ($period->status !== RentalPeriod::UNPAID) {
            $period->fill(['refund_amount' => (int) $payment->amount])->save();

            return fn () => app(RentalCancellation::class)->refundIfDue($period->rental);
        }

        $period->fill(['status' => RentalPeriod::PAID])->save();

        return fn () => $this->notifier->periodPaid($period->fresh('rental'));
    }
}
