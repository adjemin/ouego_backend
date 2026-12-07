<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\RentalPayout;
use App\Rentals\Exceptions\RentalRefused;
use App\Rentals\RentalCancellation;
use App\Rentals\RentalFulfilment;
use App\Rentals\RentalNotifier;
use App\Rentals\RentalPayouts;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Échéances des locations, chaque minute :
 *  1. annule les réservations non payées ou sans réponse à temps ;
 *  2. crée les remboursements dus qui manquent (annulation du dashboard, arrêt entre deux étapes) ;
 *  3. rappelle au chauffeur de déclarer la livraison, traite les véhicules jamais livrés, les réceptions non confirmées et les retours non déclarés ;
 *  4. crédite les versements dus et non bloqués, clôture les locations sans versement ;
 *  5. notifie les décisions prises dans le dashboard, qui n'appelle pas l'API.
 * Chaque ligne est traitée à part : une erreur n'arrête pas les autres. Relancer la commande ne change rien.
 */
class ProcessRentals extends Command
{
    private const REMINDER_HOUR = 18;

    private const NIGHT_REMINDER_HOUR = 22;

    protected $signature = 'rentals:process';

    protected $description = 'Traite les échéances des locations : annulations, remboursements, retours et versements';

    public function handle(
        RentalCancellation $cancellation,
        RentalFulfilment $fulfilment,
        RentalPayouts $payouts,
        RentalNotifier $notifier,
    ): int {
        $this->each($this->unpaid(), fn (Rental $r) => $cancellation->cancel($r, 'system', null, 'Paiement non effectué à temps'));
        $this->each(
            Rental::where('status', Rental::REQUESTED)->where('respond_by', '<', now()),
            fn (Rental $r) => $cancellation->cancel($r, 'system', null, 'Sans réponse du chauffeur'),
        );
        $this->each($this->missingRefunds(), fn (Rental $r) => $cancellation->refundIfDue($r));

        $this->each($this->undeclaredDeliveries(), fn (Rental $r) => $this->claim($r, 'delivery_reminded_at') && $notifier->deliveryReminder($r));
        $this->each(
            Rental::where('status', Rental::CONFIRMED)->where('start_date', '<', today())->whereNull('no_show_alerted_at'),
            fn (Rental $r) => $this->alertNeverDelivered($r, $notifier),
        );
        $this->each(
            Rental::where('status', Rental::CONFIRMED)->where('end_date', '<', today()),
            fn (Rental $r) => now()->gte($r->deliveryDeadline()) && $cancellation->cancel($r, 'system', null, 'Véhicule jamais livré'),
        );
        $this->each(
            Rental::whereIn('status', [Rental::ONGOING, Rental::FINISHED])->whereNull('received_at')->where('delivered_at', '<=', now()->subDay()),
            fn (Rental $r) => $fulfilment->confirmReception($r),
        );
        $this->each(
            Rental::where('status', Rental::ONGOING)->where('end_date', '<', today()),
            fn (Rental $r) => $this->finishUndeclared($r, $fulfilment),
        );

        $this->each(
            RentalPayout::where('status', RentalPayout::PENDING)->where('due_at', '<=', now()),
            fn (RentalPayout $p) => $payouts->pay($p->id),
        );
        $this->each(
            Rental::where('status', Rental::FINISHED)->where('driver_amount', 0)->whereDoesntHave('payouts'),
            fn (Rental $r) => $fulfilment->closeWithoutPayout($r),
        );

        $this->each(
            RentalListing::whereIn('status', [RentalListing::PUBLISHED, RentalListing::REJECTED])
                ->whereNotNull('reviewed_at')->whereNull('decision_notified_at'),
            fn (RentalListing $l) => $this->claim($l, 'decision_notified_at') && $notifier->listingReviewed($l),
        );
        $this->each(
            Rental::where('status', Rental::CANCELLED)->where('cancelled_by', 'admin')->whereNull('cancel_notified_at'),
            fn (Rental $r) => $this->claim($r, 'cancel_notified_at') && $notifier->statusChanged($r),
        );

        return self::SUCCESS;
    }

    private function each(Builder $query, callable $action): void
    {
        foreach ($query->orderBy('id')->get() as $row) {
            try {
                $action($row);
            } catch (RentalRefused) {
                // La ligne a changé depuis sa lecture : plus rien à faire
            } catch (\Throwable $e) {
                Log::error('rentals:process : traitement impossible', [
                    'table' => $row->getTable(),
                    'id' => $row->getKey(),
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /** Délai dépassé, sans paiement encore ouvert chez l'opérateur. */
    private function unpaid(): Builder
    {
        return Rental::where('status', Rental::PAYMENT_PENDING)
            ->where('payment_expires_at', '<', now())
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('payments')
                ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
                ->whereColumn('invoices.rental_id', 'rentals.id')
                ->where('payments.status', Payment::STATUS_PENDING)
                ->where('payments.expires_at', '>', now())
                ->whereNull('payments.deleted_at'));
    }

    /** Premier jour, en fin de journée : 18h00, ou 22h00 si seule la nuit est louée. */
    private function undeclaredDeliveries(): Builder
    {
        $shifts = array_merge(
            now()->hour >= self::REMINDER_HOUR ? [Rental::SHIFT_DAY, Rental::SHIFT_DOUBLE] : [],
            now()->hour >= self::NIGHT_REMINDER_HOUR ? [Rental::SHIFT_NIGHT] : [],
        );

        return Rental::where('status', Rental::CONFIRMED)->where('start_date', today())
            ->whereIn('shift', $shifts)->whereNull('delivery_reminded_at');
    }

    private function missingRefunds(): Builder
    {
        return Rental::where('status', Rental::CANCELLED)
            ->whereNotNull('payment_id')
            ->where('refund_amount', '>', 0)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('payment_refunds')
                ->whereColumn('payment_refunds.payment_id', 'rentals.payment_id'));
    }

    private function alertNeverDelivered(Rental $rental, RentalNotifier $notifier): void
    {
        if ($this->claim($rental, 'no_show_alerted_at')) {
            Log::critical('Location : véhicule non livré le premier jour', ['rental_id' => $rental->id, 'driver_id' => $rental->driver_id]);
            // Délai déjà dépassé : l'annulation qui suit prévient les deux
            if (now()->lt($rental->deliveryDeadline())) {
                $notifier->neverDelivered($rental);
            }
        }
    }

    private function finishUndeclared(Rental $rental, RentalFulfilment $fulfilment): void
    {
        if (now()->gte($rental->endsAt()->addHours(RentalFulfilment::UNDECLARED_RETURN_HOURS))) {
            $fulfilment->finishAutomatically($rental);
            Log::critical('Location : retour non déclaré', ['rental_id' => $rental->id, 'driver_id' => $rental->driver_id]);
        }
    }

    /** Pose la date une seule fois, si la ligne n'a pas changé de statut : celui qui la pose notifie. */
    private function claim(Model $row, string $column): bool
    {
        return $row->newQuery()->whereKey($row->getKey())->where('status', $row->status)->whereNull($column)->update([$column => now()]) === 1;
    }
}
