<?php

namespace App\Rentals;

use App\Models\Driver;
use App\Models\Rental;
use App\Models\RentalPayout;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Versements au portefeuille du chauffeur. */
class RentalPayouts
{
    public function __construct(private RentalNotifier $notifier)
    {
    }

    /** Sans effet si rien n'est dû ou si un versement existe déjà. À appeler sous le verrou de la réservation. */
    public function schedule(Rental $rental, int $amount, Carbon $dueAt): ?RentalPayout
    {
        if ($amount <= 0 || $rental->payouts()->exists()) {
            return null;
        }

        return $rental->payouts()->create([
            'driver_id' => $rental->driver_id,
            'amount' => $amount,
            'due_at' => $dueAt,
        ]);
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
            if ($rental->status === Rental::FINISHED) {
                $rental->update(['status' => Rental::CLOSED]);
                $rental->recordHistory(Rental::CLOSED, 'system', null);
            }

            return $rental;
        });

        if (! $paid) {
            return false;
        }
        $this->notifier->paidOut($paid, $payout->amount);

        return true;
    }
}
