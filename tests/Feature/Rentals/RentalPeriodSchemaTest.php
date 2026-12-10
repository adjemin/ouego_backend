<?php

namespace Tests\Feature\Rentals;

use App\Models\Invoice;
use App\Models\PaymentRefund;
use App\Models\Rental;
use App\Models\RentalPeriod;
use App\Rentals\RentalPeriodBackfill;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/**
 * Échéancier des locations : chaque réservation de l'étape 1 reçoit une période 1 qui reprend ses montants.
 */
class RentalPeriodSchemaTest extends TestCase
{
    use CreatesRentals;

    /** Réservation telle que l'étape 1 la laissait : sans période. */
    private function legacy(string $status, bool $paid = true): Rental
    {
        $rental = $paid ? $this->paidRental($status) : $this->rental($status);
        $rental->periods()->delete();
        Invoice::where('rental_id', $rental->id)->update(['rental_period_id' => null]);
        $rental->payouts()->update(['rental_period_id' => null]);

        return $rental->fresh();
    }

    /** @test */
    public function existing_rentals_get_one_period_matching_their_amounts()
    {
        $rental = $this->legacy(Rental::CLOSED);
        $payout = $rental->payouts()->create(['driver_id' => $rental->driver_id, 'amount' => 169000, 'due_at' => now(), 'status' => 'PAID']);

        $this->assertSame(1, app(RentalPeriodBackfill::class)->run());

        $period = RentalPeriod::sole();
        $this->assertSame([1, 3, 174000, 150000, 24000, 5000, RentalPeriod::PAID, $rental->payment_id], [
            $period->sequence, $period->days, $period->amount, $period->rental_amount, $period->delivery_amount,
            $period->commission_amount, $period->status, $period->payment_id,
        ]);
        $this->assertSame('2027-01-10', $period->start_date->toDateString());
        $this->assertSame('2027-01-12', $period->end_date->toDateString());
        $invoice = Invoice::where('rental_id', $rental->id)->sole();
        $this->assertSame($invoice->id, $period->invoice_id);
        $this->assertSame($period->id, $invoice->rental_period_id);
        $this->assertSame($period->id, $payout->fresh()->rental_period_id);
        $this->assertSame('standard', $rental->fresh()->cancellation_policy);
    }

    /** @test */
    public function the_backfill_runs_once()
    {
        $this->legacy(Rental::CONFIRMED);

        app(RentalPeriodBackfill::class)->run();

        $this->assertSame(0, app(RentalPeriodBackfill::class)->run());
        $this->assertSame(1, RentalPeriod::count());
    }

    /** @test */
    public function unpaid_and_cancelled_rentals_get_matching_period_statuses()
    {
        $waiting = $this->legacy(Rental::PAYMENT_PENDING, false);
        $dropped = $this->legacy(Rental::CANCELLED, false);

        app(RentalPeriodBackfill::class)->run();

        $this->assertSame(RentalPeriod::UNPAID, $waiting->periods()->sole()->status);
        $this->assertSame(RentalPeriod::CANCELLED, $dropped->periods()->sole()->status);
    }

    /** @test */
    public function backfilled_refunded_rental_is_not_refunded_again()
    {
        $rental = $this->legacy(Rental::CANCELLED);
        $rental->update(['refund_amount' => 174000, 'cancelled_at' => now(), 'cancelled_by' => 'customer']);
        PaymentRefund::create([
            'payment_id' => $rental->payment_id,
            'amount' => 174000,
            'status' => PaymentRefund::SUCCESSFUL,
            'provider' => 'fake',
            'currency_code' => 'XOF',
            'reference' => 'RFD-TEST',
        ]);

        app(RentalPeriodBackfill::class)->run();
        $this->artisan('rentals:process')->assertSuccessful();

        $this->assertSame(174000, $rental->periods()->sole()->refund_amount);
        $this->assertSame(1, PaymentRefund::count());
    }

    /** @test */
    public function two_periods_cannot_share_a_sequence()
    {
        $rental = $this->rental(Rental::CONFIRMED);

        $this->expectException(QueryException::class);
        DB::transaction(fn () => $rental->periods()->create($rental->periods()->sole()->only([
            'sequence', 'start_date', 'end_date', 'days', 'unit_price', 'rental_amount', 'amount', 'due_at', 'status',
        ])));
    }

    /** @test */
    public function rentals_made_by_the_test_helpers_have_their_period()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);

        $period = $rental->periods()->sole();
        $this->assertSame([RentalPeriod::PAID, $rental->payment_id, 174000], [$period->status, $period->payment_id, $period->amount]);
    }
}
