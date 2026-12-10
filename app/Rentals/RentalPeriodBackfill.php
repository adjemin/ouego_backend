<?php

namespace App\Rentals;

use Illuminate\Support\Facades\DB;

/**
 * Reprise des réservations de l'étape 1 : une période 1 qui reprend les montants, la facture, le paiement, le
 * remboursement et le versement de la location. Écrit en SQL, sans les modèles : la migration ne dépend pas de leur
 * évolution. Sans effet sur une location qui a déjà ses périodes.
 */
class RentalPeriodBackfill
{
    /** @return int nombre de locations reprises */
    public function run(): int
    {
        $ids = DB::table('rentals')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('rental_periods')->whereColumn('rental_periods.rental_id', 'rentals.id'))
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            $this->syncFirstPeriod($id);
        }

        return $ids->count();
    }

    /** Crée la période 1 d'une location à période unique, ou la remet en accord avec la location. */
    public function syncFirstPeriod(int $rentalId): int
    {
        return DB::transaction(function () use ($rentalId) {
            $rental = DB::table('rentals')->where('id', $rentalId)->lockForUpdate()->first();
            $invoiceId = DB::table('invoices')->where('rental_id', $rentalId)->orderBy('id')->value('id');

            $values = [
                'start_date' => $rental->start_date,
                'end_date' => $rental->end_date,
                'days' => $rental->days,
                'unit_price' => $rental->unit_price,
                'rental_amount' => $rental->rental_amount,
                'delivery_amount' => $rental->delivery_amount,
                'commission_amount' => $rental->commission_amount,
                'amount' => $rental->total_amount,
                'due_at' => $rental->payment_expires_at,
                'status' => match (true) {
                    $rental->payment_id !== null => 'PAID',
                    $rental->status === 'CANCELLED' => 'CANCELLED',
                    default => 'UNPAID',
                },
                'invoice_id' => $invoiceId,
                'payment_id' => $rental->payment_id,
                'refund_amount' => (int) $rental->refund_amount,
                'updated_at' => now(),
            ];

            $periodId = DB::table('rental_periods')->where(['rental_id' => $rentalId, 'sequence' => 1])->value('id');
            if ($periodId) {
                DB::table('rental_periods')->where('id', $periodId)->update($values);
            } else {
                $periodId = DB::table('rental_periods')->insertGetId($values + [
                    'rental_id' => $rentalId,
                    'sequence' => 1,
                    'created_at' => now(),
                ]);
            }

            if ($invoiceId) {
                DB::table('invoices')->where('id', $invoiceId)->update(['rental_period_id' => $periodId]);
            }
            DB::table('rental_payouts')->where(['rental_id' => $rentalId, 'sequence' => 1])->update(['rental_period_id' => $periodId]);

            return $periodId;
        });
    }
}
