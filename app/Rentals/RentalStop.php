<?php

namespace App\Rentals;

use App\Events\RentalStatusUpdated;
use App\Models\Driver;
use App\Models\Rental;
use App\Models\RentalPeriod;
use App\Models\RentalStopRequest;
use App\Rentals\Exceptions\RentalRefused;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Arrêt d'une location en cours : le jour de l'arrêt devient le dernier jour. Les jours payés après lui sont
 * remboursés (jamais la livraison), le chauffeur reçoit les jours utilisés. Le client arrête lui-même ; le chauffeur
 * le demande et un admin décide dans le dashboard ; un admin peut aussi arrêter directement.
 */
class RentalStop
{
    private const DEMOTION_DAYS = 30;

    public function __construct(
        private RentalCancellation $cancellation,
        private RentalSchedule $schedule,
        private RentalNotifier $notifier,
    ) {
    }

    /**
     * Remboursement par période si la location s'arrête à ce jour : jours payés postérieurs × prix de la période,
     * plafonné à la somme encaissée.
     *
     * @return array<int, int> montant par identifiant de période
     */
    public function refunds(Rental $rental, Carbon $stopDay): array
    {
        $refunds = [];
        foreach ($rental->periods()->where('status', RentalPeriod::PAID)->with('payment')->get() as $period) {
            $from = $period->start_date->copy()->max($stopDay->copy()->addDay());
            $unused = $from->gt($period->end_date) ? 0 : RentalPricing::days($from, $period->end_date);
            $amount = $from->eq($period->start_date) ? $period->rental_amount : $unused * $period->unit_price;
            $refunds[$period->id] = min($amount, (int) $period->payment?->amount);
        }

        return array_filter($refunds);
    }

    /** Ce que le client récupère s'il arrête aujourd'hui ; null si l'arrêt n'est pas possible. */
    public function customerRefund(Rental $rental): ?int
    {
        return $this->stoppable($rental, today()) ? array_sum($this->refunds($rental, today())) : null;
    }

    /** @param  string  $actor  customer|driver|admin */
    public function stop(Rental $rental, string $actor, ?int $actorId, string $reason, Carbon $stopDay, ?int $expectedRefund = null): Rental
    {
        $stopDay = $stopDay->copy()->startOfDay();

        $rental = DB::transaction(function () use ($rental, $actor, $actorId, $reason, $stopDay, $expectedRefund) {
            $locked = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== Rental::ONGOING) {
                throw new RentalRefused("Cette location n'est pas en cours");
            }
            if (! $this->stoppable($locked, $stopDay)) {
                throw new RentalRefused($stopDay->isToday() ? "La location se termine déjà aujourd'hui" : 'La location se termine déjà ce jour-là');
            }

            $refunds = $this->refunds($locked, $stopDay);
            if ($expectedRefund !== null && $expectedRefund !== array_sum($refunds)) {
                throw new RentalRefused('Le montant remboursé a changé', 409, ['stop_refund' => array_sum($refunds)]);
            }

            foreach ($locked->periods()->lockForUpdate()->get() as $period) {
                $period->fill([
                    'refund_amount' => $refunds[$period->id] ?? $period->refund_amount,
                    'status' => $period->status === RentalPeriod::UNPAID ? RentalPeriod::CANCELLED : $period->status,
                ])->save();
            }
            RentalSchedule::moveEnd($locked, $stopDay);
            $locked->fill([
                'stop_day' => $stopDay->toDateString(),
                'stopped_at' => now(),
                'stopped_by' => $actor,
                'stop_reason' => $reason,
                'refund_amount' => (int) $locked->periods()->sum('refund_amount'),
            ]);
            $this->schedule->syncTotals($locked);
            app(RentalExtensions::class)->cancelPending($locked);
            $locked->recordHistory(Rental::ONGOING, $actor, $actorId, "Arrêt : {$reason}");

            return $locked;
        });

        $this->cancellation->refundIfDue($rental);
        RentalStatusUpdated::dispatch($rental);
        $this->notifier->stopped($rental);

        return $rental;
    }

    public function requestByDriver(Rental $rental, Driver $driver, string $reason): RentalStopRequest
    {
        $request = DB::transaction(function () use ($rental, $driver, $reason) {
            $locked = Rental::whereKey($rental->id)->where('driver_id', $driver->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== Rental::ONGOING) {
                throw new RentalRefused("Cette location n'est pas en cours");
            }
            if ($this->openRequest($locked)) {
                throw new RentalRefused("Une demande d'arrêt est déjà en cours");
            }

            return $locked->stopRequests()->create([
                'requested_by' => 'driver',
                'requester_id' => $driver->id,
                'reason' => $reason,
            ]);
        });

        $this->notifier->stopRequested($rental);

        return $request;
    }

    public function withdraw(Rental $rental, Driver $driver): void
    {
        $withdrawn = $rental->stopRequests()->where(['requested_by' => 'driver', 'status' => RentalStopRequest::PENDING])
            ->update(['status' => RentalStopRequest::WITHDRAWN]);
        if ($withdrawn === 0) {
            throw new RentalRefused("Aucune demande d'arrêt en attente");
        }
    }

    /** Demande en attente, ou décision pas encore appliquée. */
    public function openRequest(Rental $rental): ?RentalStopRequest
    {
        return $rental->stopRequests()
            ->where(fn ($q) => $q->where('status', RentalStopRequest::PENDING)
                ->orWhere(fn ($d) => $d->where('status', RentalStopRequest::APPROVED)->whereNull('applied_at')))
            ->first();
    }

    /**
     * Applique une décision écrite par le dashboard, une seule fois : arrêt au jour de la décision (pénalité et
     * annonce moins visible si l'admin l'a demandé pour un chauffeur), ou refus notifié au chauffeur.
     */
    public function applyDecision(RentalStopRequest $request): void
    {
        $claimed = RentalStopRequest::whereKey($request->id)->whereNull('applied_at')
            ->whereIn('status', [RentalStopRequest::APPROVED, RentalStopRequest::REFUSED])
            ->update(['applied_at' => now()]);
        if ($claimed !== 1) {
            return;
        }
        $request->refresh();
        $rental = $request->rental;

        if ($request->status === RentalStopRequest::REFUSED) {
            $this->notifier->stopRequestRefused($rental, $request);

            return;
        }

        try {
            $this->stop($rental, $request->requested_by, $request->requester_id, $request->reason, $request->decided_at ?? now());
        } catch (RentalRefused $e) {
            Log::warning("Location : arrêt validé mais non appliqué ({$e->getMessage()})", ['rental_id' => $rental->id, 'stop_request_id' => $request->id]);

            return;
        }

        if ($request->requested_by === 'driver' && $request->apply_penalty) {
            DB::transaction(function () use ($rental) {
                $driver = Driver::withTrashed()->whereKey($rental->driver_id)->lockForUpdate()->firstOrFail();
                if (($penalty = RentalMarketplace::cancelPenalty()) > 0) {
                    $driver->debitBalance($penalty, null, $rental->id);
                }
                $rental->listing()->update(['demoted_until' => now()->addDays(self::DEMOTION_DAYS)]);
            });
        }
    }

    /** Le jour de l'arrêt est un jour de la location, avant le dernier. */
    private function stoppable(Rental $rental, Carbon $day): bool
    {
        return $rental->status === Rental::ONGOING && $day->gte($rental->start_date) && $day->lt($rental->end_date);
    }
}
