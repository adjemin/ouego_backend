<?php

namespace Tests\Feature\Rentals;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Rental;
use App\Models\RentalPeriod;
use App\Rentals\RentalSchedule;
use Carbon\Carbon;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Une réservation de plus de 7 jours est découpée en périodes ; seule la première se paie à la réservation. */
class RentalScheduleTest extends TestCase
{
    use CreatesRentals;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->openMarketplace();
        $this->fakeGoogle();
        $this->customer = $this->rentalCustomer();
    }

    /** @test */
    public function split_cuts_seven_day_slices()
    {
        $slices = RentalSchedule::split(Carbon::parse('2026-12-15'), Carbon::parse('2026-12-31'));

        $this->assertSame([7, 7, 3], array_column($slices, 'days'));
        $this->assertSame([1, 2, 3], array_column($slices, 'sequence'));
        $this->assertSame('2026-12-22', $slices[1]['start_date']->toDateString());
        $this->assertSame('2026-12-31', $slices[2]['end_date']->toDateString());
        $this->assertSame('2026-12-21 18:00:00', RentalSchedule::dueAt(Carbon::parse('2026-12-22'))->toDateTimeString());
    }

    /** @test */
    public function seventeen_days_make_three_periods()
    {
        $listing = $this->listing(['max_days' => null]);

        $id = $this->book($listing, $this->customer, ['end_date' => '2026-12-31', 'expected_total' => 874000])
            ->assertOk()->json('data.id');

        $rental = Rental::findOrFail($id);
        $this->assertSame([17, 850000, 874000, 869000], [$rental->days, $rental->rental_amount, $rental->total_amount, $rental->driver_amount]);

        $periods = $rental->periods;
        $this->assertSame([7, 7, 3], $periods->pluck('days')->all());
        $this->assertSame([374000, 350000, 150000], $periods->pluck('amount')->all());
        $this->assertSame([24000, 0, 0], $periods->pluck('delivery_amount')->all());
        $this->assertSame([5000, 0, 0], $periods->pluck('commission_amount')->all());
        $this->assertSame([RentalPeriod::UNPAID], $periods->pluck('status')->unique()->values()->all());
        $this->assertTrue($periods[0]->due_at->eq($rental->payment_expires_at));
        $this->assertSame('2026-12-21 18:00:00', $periods[1]->due_at->toDateTimeString());

        $invoices = Invoice::where('rental_id', $rental->id)->orderBy('id')->get();
        $this->assertSame([374000, 350000, 150000], $invoices->pluck('total')->map(fn ($t) => (int) $t)->all());
        $this->assertSame($periods->pluck('id')->all(), $invoices->pluck('rental_period_id')->all());
        $this->assertSame($periods->pluck('invoice_id')->all(), $invoices->pluck('id')->all());
        $this->assertSame($invoices[0]->id, $rental->invoice->id);
    }

    /** @test */
    public function short_rental_keeps_one_period()
    {
        $id = $this->book($this->listing(), $this->customer)->assertOk()->json('data.id');

        $period = Rental::findOrFail($id)->periods()->sole();
        $this->assertSame([3, 174000, 24000, 5000], [$period->days, $period->amount, $period->delivery_amount, $period->commission_amount]);
    }

    /** @test */
    public function the_first_payment_is_shown_for_a_long_rental()
    {
        $listing = $this->listing(['max_days' => null]);

        $this->actingAs($this->customer, 'api-customers')->getJson("/api/v1/rental-listings/{$listing->id}?".http_build_query([
            'start_date' => '2026-12-15', 'end_date' => '2026-12-31', 'shift' => 'day', 'latitude' => 5.36, 'longitude' => -3.98,
        ]))->assertOk()
            ->assertJsonPath('data.first_payment_amount', 374000)
            ->assertJsonPath('data.payment_schedule', [
                ['label' => 'À la réservation', 'amount' => 374000],
                ['label' => 'Au plus tard le 21/12/2026 à 18h', 'amount' => 350000],
                ['label' => 'Au plus tard le 28/12/2026 à 18h', 'amount' => 150000],
            ]);
    }

    /** @test */
    public function long_rental_is_payable_when_first_payment_is_under_the_cap()
    {
        // 60 jours à 250 000 : 15 024 000 au total, mais 1 774 000 à la réservation
        $listing = $this->listing(['day_price' => 250000, 'max_days' => null]);

        $this->book($listing, $this->customer, ['end_date' => '2027-02-12', 'expected_total' => 15024000])->assertOk();
    }

    /** @test */
    public function rental_is_refused_when_first_payment_exceeds_the_cap()
    {
        $listing = $this->listing(['day_price' => 300000, 'max_days' => null]);

        $this->book($listing, $this->customer, ['end_date' => '2026-12-21', 'expected_total' => 2124000])
            ->assertStatus(400)->assertJsonPath('message', 'Montant trop élevé pour le paiement en ligne : réduisez la durée');
    }
}
