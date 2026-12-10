<?php

namespace Tests\Feature\Rentals;

use App\Jobs\ProcessRefund;
use App\Jobs\SendSms;
use App\Models\Rental;
use App\Models\RentalPayout;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Tests\Support\CreatesRentals;
use Tests\Support\DrivesLongRentals;
use Tests\TestCase;

/** Un versement par période, 24 h après la fin de la période ; la commission sur la première seulement. */
class RentalPeriodPayoutTest extends TestCase
{
    use CreatesRentals;
    use DrivesLongRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendSms::class, ProcessRefund::class]);
    }

    /** @test */
    public function seventeen_day_rental_pays_the_driver_three_times()
    {
        $rental = $this->deliveredLongRental();
        $this->confirmPayment($this->payPeriod($rental, 2));

        // Fin de la période 1 : 22 décembre à 00:00 ; versement dû 24 h plus tard
        $this->processAt('2026-12-22 00:00:00');
        $first = RentalPayout::sole();
        $this->assertSame([1, 369000, '2026-12-23 00:00:00'], [$first->sequence, $first->amount, $first->due_at->toDateTimeString()]);
        $this->assertSame($this->period($rental, 1)->id, $first->rental_period_id);

        $this->processAt('2026-12-23 00:00:00');
        $this->assertSame(RentalPayout::PAID, $first->fresh()->status);
        $this->assertEquals(369000, $rental->driver->fresh()->current_balance);

        $this->confirmPayment($this->payPeriod($rental, 3));
        $this->processAt('2026-12-29 00:00:00');
        $this->assertSame([369000, 350000], RentalPayout::orderBy('sequence')->pluck('amount')->all());

        $this->returnVehicle($rental)->assertStatus(400);
        Carbon::setTestNow('2026-12-31 17:00:00');
        $this->returnVehicle($rental)->assertOk();
        $this->assertSame([369000, 350000, 150000], RentalPayout::orderBy('sequence')->pluck('amount')->all());
        $this->assertSame('2027-01-02 00:00:00', RentalPayout::where('sequence', 3)->sole()->due_at->toDateTimeString());

        $this->processAt('2027-01-02 00:00:00');
        $this->assertEquals(869000, $rental->driver->fresh()->current_balance);
        $this->assertSame(Rental::CLOSED, $rental->fresh()->status);
    }

    /** @test */
    public function night_shift_period_ends_at_seven()
    {
        $rental = $this->deliveredLongRental(['night_price' => 40000], 'night');
        $this->confirmPayment($this->payPeriod($rental, 2));

        $this->assertSame('2026-12-21 18:00:00', $this->period($rental, 2)->due_at->toDateTimeString());
        $this->processAt('2026-12-22 06:59:00');
        $this->assertSame(0, RentalPayout::count());
        $this->processAt('2026-12-22 07:00:00');
        $payout = RentalPayout::sole();
        $this->assertSame([7 * 40000 + 24000 - 5000, '2026-12-23 07:00:00'], [$payout->amount, $payout->due_at->toDateTimeString()]);
    }

    /** @test */
    public function held_period_payout_keeps_the_rental_open()
    {
        $rental = $this->deliveredLongRental();
        $this->confirmPayment($this->payPeriod($rental, 2));
        $this->confirmPayment($this->payPeriod($rental, 3));
        $this->processAt('2026-12-29 00:00:00');
        RentalPayout::where('sequence', 2)->update(['status' => RentalPayout::HELD]);
        Carbon::setTestNow('2026-12-31 17:00:00');
        $this->returnVehicle($rental)->assertOk();

        $this->processAt('2027-01-03 00:00:00');

        $this->assertSame(Rental::FINISHED, $rental->fresh()->status);
        $this->assertEquals(369000 + 150000, $rental->driver->fresh()->current_balance);
    }
}
