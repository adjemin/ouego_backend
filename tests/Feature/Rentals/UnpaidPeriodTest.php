<?php

namespace Tests\Feature\Rentals;

use App\Jobs\ProcessRefund;
use App\Jobs\SendSms;
use App\Models\CustomerNotification;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentalPayout;
use App\Models\RentalPeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Tests\Support\CreatesRentals;
use Tests\Support\DrivesLongRentals;
use Tests\TestCase;

/** Période 2 (22-28 décembre) à payer avant le 21 décembre à 18h ; rappels à 10h les 19 et 21 décembre. */
class UnpaidPeriodTest extends TestCase
{
    use CreatesRentals;
    use DrivesLongRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendSms::class, ProcessRefund::class]);
    }

    private function reminders(Rental $rental): int
    {
        return CustomerNotification::where(['customer_id' => $rental->customer_id, 'title' => 'Paiement à faire'])->count();
    }

    /** @test */
    public function unpaid_second_period_ends_the_rental_after_day_seven()
    {
        $rental = $this->deliveredLongRental();

        $this->processAt('2026-12-21 18:00:00');
        $this->assertSame('2026-12-31', $rental->fresh()->end_date->toDateString());

        $this->processAt('2026-12-21 18:01:00');
        $rental->refresh();
        $this->assertSame([Rental::ONGOING, '2026-12-21', '2026-12-21'], [$rental->status, $rental->end_date->toDateString(), $rental->blocked_until->toDateString()]);
        $this->assertSame([7, 350000, 374000, 369000], [$rental->days, $rental->rental_amount, $rental->total_amount, $rental->driver_amount]);
        $this->assertSame([RentalPeriod::PAID, RentalPeriod::CANCELLED, RentalPeriod::CANCELLED], $rental->periods()->pluck('status')->all());
        $this->assertSame('Période impayée', $rental->histories()->reorder('id', 'desc')->first()->reason);
        $this->assertSame(1, CustomerNotification::where(['customer_id' => $rental->customer_id, 'title' => 'Location terminée'])->count());

        // Les jours libérés redeviennent réservables
        Carbon::setTestNow('2026-12-21 19:00:00');
        $this->book($rental->listing, $this->rentalCustomer(), ['start_date' => '2026-12-22', 'end_date' => '2026-12-24'])->assertOk();
    }

    /** @test */
    public function pending_operator_payment_gets_its_chance()
    {
        $rental = $this->deliveredLongRental();
        Carbon::setTestNow('2026-12-21 17:55:00');
        Payment::whereKey($this->payPeriod($rental, 2))->update(['expires_at' => '2026-12-21 18:05:00']);

        $this->processAt('2026-12-21 18:01:00');
        $this->assertSame(RentalPeriod::UNPAID, $this->period($rental, 2)->status);

        $this->processAt('2026-12-21 18:06:00');
        $this->assertSame(RentalPeriod::CANCELLED, $this->period($rental, 2)->status);
        $this->assertSame('2026-12-21', $rental->fresh()->end_date->toDateString());
    }

    /** @test */
    public function reminders_are_sent_once_at_ten()
    {
        $rental = $this->deliveredLongRental();

        $this->processAt('2026-12-19 09:59:00');
        $this->assertSame(0, $this->reminders($rental));
        $this->processAt('2026-12-19 10:00:00');
        $this->processAt('2026-12-19 15:00:00');
        $this->assertSame(1, $this->reminders($rental));
        $this->processAt('2026-12-21 10:00:00');
        $this->assertSame(2, $this->reminders($rental));
        Bus::assertDispatched(SendSms::class, fn (SendSms $job) => str_contains($job->message, '350 000 F'));

        $this->confirmPayment($this->payPeriod($rental, 2));
        $this->processAt('2026-12-26 10:00:00');
        $this->processAt('2026-12-28 10:00:00');
        $this->assertSame(4, $this->reminders($rental), 'la période 3 est rappelée les 26 et 28 décembre');
    }

    /** @test */
    public function a_paid_period_is_not_reminded()
    {
        $rental = $this->deliveredLongRental();
        Carbon::setTestNow('2026-12-16 10:00:00');
        $this->confirmPayment($this->payPeriod($rental, 2));

        $this->processAt('2026-12-19 10:00:00');
        $this->processAt('2026-12-21 10:00:00');

        $this->assertSame(0, $this->reminders($rental));
    }

    /** @test */
    public function driver_can_return_the_vehicle_after_an_unpaid_end()
    {
        $rental = $this->deliveredLongRental();
        $this->processAt('2026-12-21 18:01:00');

        $this->returnVehicle($rental)->assertOk();

        $this->assertSame(Rental::FINISHED, $rental->fresh()->status);
        $this->assertSame(369000, RentalPayout::sole()->amount);
    }
}
