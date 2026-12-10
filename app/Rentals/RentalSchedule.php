<?php

namespace App\Rentals;

use App\Models\Invoice;
use App\Models\Rental;
use App\Models\RentalPeriod;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Échéancier : périodes de 7 jours à partir du premier jour, la dernière plus courte. Chaque période a sa facture ;
 * la période 1 porte la livraison et la commission et se paie à la réservation, les suivantes la veille de leur
 * premier jour à 18h au plus tard.
 */
class RentalSchedule
{
    public const DUE_HOUR = 18;

    /** @return list<array{sequence: int, start_date: Carbon, end_date: Carbon, days: int}> */
    public static function split(Carbon $start, Carbon $end, int $firstSequence = 1): array
    {
        $slices = [];
        $from = $start->copy()->startOfDay();
        $last = $end->copy()->startOfDay();
        for ($sequence = $firstSequence; $from->lte($last); $sequence++) {
            $to = $from->copy()->addDays(RentalMarketplace::PERIOD_DAYS - 1)->min($last);
            $slices[] = ['sequence' => $sequence, 'start_date' => $from, 'end_date' => $to, 'days' => RentalPricing::days($from, $to)];
            $from = $to->copy()->addDay();
        }

        return $slices;
    }

    /** Date limite de paiement d'une période suivante : la veille de son premier jour à 18h. */
    public static function dueAt(Carbon $periodStart): Carbon
    {
        return $periodStart->copy()->startOfDay()->subDay()->setTime(self::DUE_HOUR, 0);
    }

    /**
     * Ce que le client paie et quand, pour l'affichage avant réservation.
     *
     * @return list<array{label: string, amount: int}>
     */
    public static function preview(Carbon $start, Carbon $end, int $unitPrice, int $deliveryAmount): array
    {
        return array_map(fn (array $slice) => [
            'label' => $slice['sequence'] === 1
                ? 'À la réservation'
                : 'Au plus tard le '.self::dueAt($slice['start_date'])->format('d/m/Y').' à '.self::DUE_HOUR.'h',
            'amount' => $slice['days'] * $unitPrice + ($slice['sequence'] === 1 ? $deliveryAmount : 0),
        ], self::split($start, $end));
    }

    /**
     * Totaux de la location recalculés sur ses périodes non annulées, limitées à sa date de fin, après une fin
     * anticipée, un arrêt ou une prolongation. À appeler sous le verrou de la location ; enregistre la location.
     */
    public function syncTotals(Rental $rental): void
    {
        $end = Carbon::parse($rental->end_date);
        $rentalAmount = 0;
        $delivery = 0;
        foreach ($rental->periods()->where('status', '!=', RentalPeriod::CANCELLED)->get() as $period) {
            if ($period->start_date->gt($end)) {
                continue;
            }
            $rentalAmount += $period->end_date->lte($end)
                ? $period->rental_amount
                : RentalPricing::days($period->start_date, $end) * $period->unit_price;
            $delivery += $period->delivery_amount;
        }

        $rental->fill([
            'days' => RentalPricing::days(Carbon::parse($rental->start_date), $end),
            'rental_amount' => $rentalAmount,
            'total_amount' => $rentalAmount + $delivery,
            'driver_amount' => max(0, $rentalAmount + $delivery - $rental->commission_amount),
        ])->save();
    }

    /** Nouvelle date de fin : la remise en état suit, avec le même nombre de jours. */
    public static function moveEnd(Rental $rental, Carbon $end): void
    {
        $turnaround = (int) $rental->end_date->diffInDays($rental->blocked_until);
        $rental->end_date = $end->toDateString();
        $rental->blocked_until = $end->copy()->addDays($turnaround)->toDateString();
    }

    /**
     * Crée les périodes non payées et leurs factures. Avec $withBookingCharges, la première porte la livraison et la
     * commission de la location et sa date limite est celle du paiement de la réservation. À appeler sous le verrou
     * de la location.
     *
     * @return Collection<int, RentalPeriod>
     */
    public function createPeriods(Rental $rental, Carbon $start, Carbon $end, int $unitPrice, int $firstSequence, bool $withBookingCharges): Collection
    {
        return collect(self::split($start, $end, $firstSequence))->map(function (array $slice) use ($rental, $unitPrice, $withBookingCharges) {
            $first = $withBookingCharges && $slice['sequence'] === 1;
            $rentalAmount = $slice['days'] * $unitPrice;
            $delivery = $first ? $rental->delivery_amount : 0;
            $commission = $first ? $rental->commission_amount : 0;

            $period = $rental->periods()->create($slice + [
                'unit_price' => $unitPrice,
                'rental_amount' => $rentalAmount,
                'delivery_amount' => $delivery,
                'commission_amount' => $commission,
                'amount' => $rentalAmount + $delivery,
                'due_at' => $first ? $rental->payment_expires_at : self::dueAt($slice['start_date']),
                'status' => RentalPeriod::UNPAID,
            ]);

            // order_id reste vide : cette facture ne peut pas être prise pour celle d'une commande
            $invoice = Invoice::create([
                'rental_id' => $rental->id,
                'rental_period_id' => $period->id,
                'order_source' => 'rentals',
                'customer_id' => $rental->customer_id,
                'reference' => 'RENTAL-'.$rental->reference.($slice['sequence'] > 1 ? '-'.$slice['sequence'] : ''),
                'subtotal' => $rentalAmount,
                'fees_delivery' => $delivery,
                'total' => $period->amount,
                'status' => Invoice::UNPAID,
                'is_paid_by_customer' => false,
                'currency_code' => 'XOF',
                'driver_due' => max(0, $period->amount - $commission),
                'service_due' => $commission,
            ]);
            $period->update(['invoice_id' => $invoice->id]);

            return $period;
        });
    }
}
