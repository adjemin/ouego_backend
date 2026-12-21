<?php

namespace App\Rentals;

use App\Models\Driver;
use App\Models\Rental;
use App\Models\RentalPayout;
use App\Models\RentalPeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Versements au portefeuille du chauffeur. */
class RentalPayouts
{
    public function __construct(private RentalNotifier $notifier)
    {
    }

    private const DELAY_HOURS = 24;

    /**
     * Part du chauffeur sur une réservation annulée, rattachée à la période 1. Sans effet si rien n'est dû ou si un
     * versement existe déjà. À appeler sous le verrou de la réservation.
     */
    public function schedule(Rental $rental, int $amount, Carbon $dueAt): ?RentalPayout
    {
        if ($amount <= 0 || $rental->payouts()->exists()) {
            return null;
        }

        return $rental->payouts()->create([
            'rental_period_id' => $rental->periods()->where('sequence', 1)->value('id'),
            'driver_id' => $rental->driver_id,
            'amount' => $amount,
            'due_at' => $dueAt,
        ]);
    }

    /**
     * Versement d'une période payée, une fois son montant définitif : jours utilisés (jusqu'à la fin de la location)
     * × prix de la période, plus la livraison et moins la commission pour la période 1. Dû 24 h après la fin de la
     * période, et au plus tôt 24 h après la fin de la location si elle est terminée. Sans effet si rien n'est dû ou si
     * la période a déjà son versement. À appeler sous le verrou de la réservation.
     */
    public function schedulePeriod(Rental $rental, RentalPeriod $period): ?RentalPayout
    {
        // Un versement repris de l'étape 1 n'est rattaché qu'à son numéro
        if ($period->status !== RentalPeriod::PAID
            || $rental->payouts()->where(fn ($q) => $q->where('rental_period_id', $period->id)->orWhere('sequence', $period->sequence))->exists()) {
            return null;
        }

        $lastDay = $period->end_date->copy()->min($rental->end_date);
        $usedDays = $lastDay->lt($period->start_date) ? 0 : RentalPricing::days($period->start_date, $lastDay);
        $rentalAmount = $lastDay->gte($period->end_date) ? $period->rental_amount : $usedDays * $period->unit_price;
        $amount = $rentalAmount + $period->delivery_amount - $period->commission_amount;
        if ($usedDays === 0 || $amount <= 0) {
            return null;
        }

        $dueAt = $period->replicate()->fill(['end_date' => $lastDay])->endsAt($rental->shift)->addHours(self::DELAY_HOURS);
        if ($rental->finished_at) {
            $dueAt = $dueAt->max($rental->finished_at->copy()->addHours(self::DELAY_HOURS));
        }

        return $rental->payouts()->create([
            'rental_period_id' => $period->id,
            'sequence' => $period->sequence,
            'driver_id' => $rental->driver_id,
            'amount' => $amount,
            'due_at' => $dueAt,
        ]);
    }

    /** Planifie les versements des périodes payées et révolues ; toutes si la location est terminée. */
    public function scheduleDue(Rental $rental): void
    {
        DB::transaction(function () use ($rental) {
            $rental = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            if (! in_array($rental->status, [Rental::ONGOING, Rental::FINISHED], true)) {
                return;
            }
            foreach ($rental->periods()->where('status', RentalPeriod::PAID)->get() as $period) {
                // En cours : seules les périodes finies avant la fin prévue sont définitives
                if ($rental->status === Rental::FINISHED
                    || ($period->end_date->lt($rental->end_date) && $period->endsAt($rental->shift)->lte(now()))) {
                    $this->schedulePeriod($rental, $period);
                }
            }
        });
    }

    /**
     * Location terminée dont tous les versements sont faits ou annulés : elle est clôturée. Sans versement, elle
     * l'est 24 h après sa fin, le délai laissé au client.
     */
    public function closeIfSettled(Rental $rental): bool
    {
        return DB::transaction(function () use ($rental) {
            $rental = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            if ($rental->status !== Rental::FINISHED
                || $rental->payouts()->whereIn('status', [RentalPayout::PENDING, RentalPayout::HELD])->exists()) {
                return false;
            }
            // Sans aucun versement, le délai laissé au client pour contester passe d'abord
            $settledAt = $rental->endsAt()->max($rental->finished_at ?? $rental->endsAt())->addHours(self::DELAY_HOURS);
            if (! $rental->payouts()->exists() && now()->lt($settledAt)) {
                return false;
            }

            $rental->update(['status' => Rental::CLOSED]);
            $rental->recordHistory(Rental::CLOSED, 'system', null, $rental->payouts()->exists() ? null : 'Aucun versement dû');

            return true;
        });
    }

    /** Crédite un versement dû. Le crédit et le passage à PAID sont dans la même transaction : jamais deux versements. */
    public function pay(int $payoutId): bool
    {
        $payout = RentalPayout::findOrFail($payoutId);

        $paid = DB::transaction(function () use ($payout) {
            $driver = Driver::withTrashed()->whereKey($payout->driver_id)->lockForUpdate()->firstOrFail();
            $rental = Rental::whereKey($payout->rental_id)->lockForUpdate()->firstOrFail();
            $payout = RentalPayout::whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($payout->status !== RentalPayout::PENDING || $payout->due_at->isFuture()) {
                return null;
            }

            $payout->update(['status' => RentalPayout::PAID, 'paid_at' => now()]);
            $driver->creditBalance($payout->amount, null, $rental->id);

            return $rental;
        });

        if (! $paid) {
            return false;
        }
        $this->closeIfSettled($paid);
        $this->notifier->paidOut($paid->fresh(), $payout->amount);

        return true;
    }
}
