<?php

namespace Tests\Feature\Rentals;

use App\Jobs\ProcessRefund;
use App\Jobs\SendSms;
use App\Models\CustomerNotification;
use App\Models\DriverNotification;
use App\Models\PaymentRefund;
use App\Models\Rental;
use App\Models\RentalPayout;
use App\Models\RentalPeriod;
use App\Models\RentalStopRequest;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\Support\DrivesLongRentals;
use Tests\TestCase;

/** 17 jours du 15 au 31 décembre, livrée, périodes 1 (15-21) et 2 (22-28) payées. */
class RentalStopTest extends TestCase
{
    use CreatesRentals;
    use DrivesLongRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendSms::class, ProcessRefund::class]);
    }

    private function twoPeriodsPaid(): Rental
    {
        $rental = $this->deliveredLongRental();
        $this->confirmPayment($this->payPeriod($rental, 2));
        Setting::updateOrCreate(['name' => 'RENTAL_DRIVER_CANCEL_PENALTY'], ['value' => '5000']);

        return $rental->fresh();
    }

    private function stop(Rental $rental, ?int $expected = null): TestResponse
    {
        $shown = $this->actingAs($rental->customer, 'api-customers')->getJson("/api/v1/rentals/{$rental->id}")->json('data.stop_refund');

        return $this->actingAs($rental->customer, 'api-customers')->putJson("/api/v1/rentals/{$rental->id}/stop", [
            'reason' => 'Chantier arrêté',
            'expected_refund' => $expected ?? $shown,
        ]);
    }

    private function driverRequest(Rental $rental, string $action = 'stop-request', array $data = ['reason' => 'Panne moteur']): TestResponse
    {
        return $this->actingAs($rental->driver, 'api-drivers')->putJson("/api/v1/drivers/rentals/{$rental->id}/{$action}", $data);
    }

    private function refunds(): array
    {
        return PaymentRefund::orderBy('id')->pluck('amount')->map(fn ($a) => (int) $a)->all();
    }

    /** @test */
    public function customer_stops_on_day_ten()
    {
        $rental = $this->twoPeriodsPaid();
        Carbon::setTestNow('2026-12-24 09:00:00');

        $this->stop($rental)->assertOk()->assertJsonPath('data.stop.day', '2026-12-24')->assertJsonPath('data.stop.by', 'customer');

        $rental->refresh();
        $this->assertSame(['2026-12-24', 'customer', 'Chantier arrêté'], [$rental->end_date->toDateString(), $rental->stopped_by, $rental->stop_reason]);
        $this->assertSame([0, 200000, 0], $rental->periods()->pluck('refund_amount')->all());
        $this->assertSame(RentalPeriod::CANCELLED, $this->period($rental, 3)->status);
        $this->assertSame([200000], $this->refunds());
        $this->assertSame([10, 500000, 524000, 519000], [$rental->days, $rental->rental_amount, $rental->total_amount, $rental->driver_amount]);

        $this->returnVehicle($rental)->assertOk();
        $this->assertSame([369000, 150000], RentalPayout::orderBy('sequence')->pluck('amount')->all());
        $this->assertSame(1, DriverNotification::where(['driver_id' => $rental->driver_id, 'title' => 'Location arrêtée'])->count());
    }

    /** @test */
    public function stop_on_day_three_refunds_period_two_in_full_and_part_of_period_one()
    {
        $rental = $this->twoPeriodsPaid();
        Carbon::setTestNow('2026-12-17 09:00:00');

        $this->stop($rental)->assertOk();
        $this->returnVehicle($rental)->assertOk();

        // Période 1 : jours 18 à 21 ; période 2, payée d'avance : en entier
        $this->assertSame([200000, 350000], $this->refunds());
        $this->assertSame([169000], RentalPayout::pluck('amount')->all());
    }

    /** @test */
    public function stop_with_pending_operator_payment()
    {
        $rental = $this->twoPeriodsPaid();
        Carbon::setTestNow('2026-12-24 09:00:00');
        $paymentId = $this->payPeriod($rental, 3);

        $this->stop($rental)->assertOk();
        $this->assertSame(RentalPeriod::CANCELLED, $this->period($rental, 3)->status);
        $this->confirmPayment($paymentId);

        $this->assertSame([200000, 150000], $this->refunds());
    }

    /** @test */
    public function expected_refund_mismatch_returns_409()
    {
        $rental = $this->twoPeriodsPaid();
        Carbon::setTestNow('2026-12-24 09:00:00');

        $this->stop($rental, 1000)->assertStatus(409)->assertJsonPath('data.stop_refund', 200000);
        $this->assertSame('2026-12-31', $rental->fresh()->end_date->toDateString());
    }

    /** @test */
    public function only_an_ongoing_rental_before_its_last_day_can_be_stopped()
    {
        $rental = $this->longRental();
        Carbon::setTestNow('2026-12-15 07:00:00');
        $this->stop($rental, 0)->assertStatus(400);

        $delivered = $this->twoPeriodsPaid();
        Carbon::setTestNow('2026-12-31 09:00:00');
        $this->stop($delivered, 0)->assertStatus(400)->assertJsonPath('message', 'La location se termine déjà aujourd\'hui');
    }

    /** @test */
    public function driver_request_approved_with_penalty()
    {
        $rental = $this->twoPeriodsPaid();
        Carbon::setTestNow('2026-12-23 09:00:00');
        $this->driverRequest($rental)->assertOk()->assertJsonPath('data.stop_request.status', 'PENDING');
        $this->assertSame(1, CustomerNotification::where(['customer_id' => $rental->customer_id, 'title' => "Demande d'arrêt du chauffeur"])->count());

        // Décision écrite par le dashboard le lendemain
        RentalStopRequest::sole()->update(['status' => RentalStopRequest::APPROVED, 'apply_penalty' => true, 'decided_by' => 1, 'decided_at' => '2026-12-24 08:00:00']);
        $this->processAt('2026-12-24 08:01:00');
        $this->processAt('2026-12-24 08:02:00');

        $rental->refresh();
        $this->assertSame(['2026-12-24', 'driver', 'Panne moteur'], [$rental->end_date->toDateString(), $rental->stopped_by, $rental->stop_reason]);
        $this->assertSame([200000], $this->refunds());
        // Période 1 versée le 23 décembre, puis la pénalité
        $this->assertEquals(369000 - 5000, $rental->driver->fresh()->current_balance);
        $this->assertTrue($rental->listing->fresh()->demoted_until->isFuture());
        $this->assertNotNull(RentalStopRequest::sole()->applied_at);
    }

    /** @test */
    public function driver_request_approved_without_penalty()
    {
        $rental = $this->twoPeriodsPaid();
        Carbon::setTestNow('2026-12-23 09:00:00');
        $this->driverRequest($rental)->assertOk();
        RentalStopRequest::sole()->update(['status' => RentalStopRequest::APPROVED, 'apply_penalty' => false, 'decided_by' => 1, 'decided_at' => now()]);

        $this->processAt('2026-12-23 09:01:00');

        $this->assertSame('2026-12-23', $rental->fresh()->end_date->toDateString());
        $this->assertEquals(369000, $rental->driver->fresh()->current_balance);
        $this->assertNull($rental->listing->fresh()->demoted_until);
    }

    /** @test */
    public function driver_request_refused_notifies_driver()
    {
        $rental = $this->twoPeriodsPaid();
        Carbon::setTestNow('2026-12-23 09:00:00');
        $this->driverRequest($rental)->assertOk();
        RentalStopRequest::sole()->update(['status' => RentalStopRequest::REFUSED, 'decision_reason' => 'Location à honorer', 'decided_by' => 1, 'decided_at' => now()]);

        $this->processAt('2026-12-23 09:01:00');
        $this->processAt('2026-12-23 09:02:00');

        $this->assertSame('2026-12-31', $rental->fresh()->end_date->toDateString());
        $this->assertSame(1, DriverNotification::where(['driver_id' => $rental->driver_id, 'title' => "Demande d'arrêt refusée"])->count());
    }

    /** @test */
    public function driver_withdraws_request()
    {
        $rental = $this->twoPeriodsPaid();
        $this->driverRequest($rental)->assertOk();

        $this->driverRequest($rental, 'stop-request/cancel', [])->assertOk()->assertJsonPath('data.stop_request', null);

        $this->assertSame(RentalStopRequest::WITHDRAWN, RentalStopRequest::sole()->status);
    }

    /** @test */
    public function second_pending_request_is_refused()
    {
        $rental = $this->twoPeriodsPaid();
        $this->driverRequest($rental)->assertOk();

        $this->driverRequest($rental)->assertStatus(400)->assertJsonPath('message', "Une demande d'arrêt est déjà en cours");
        $this->driverRequest($rental, 'stop-request', [])->assertStatus(422);
    }

    /** @test */
    public function admin_stop_request_applies_like_customer_stop()
    {
        $rental = $this->twoPeriodsPaid();
        RentalStopRequest::create([
            'rental_id' => $rental->id, 'requested_by' => 'admin', 'requester_id' => 1, 'reason' => 'Plainte du client',
            'status' => RentalStopRequest::APPROVED, 'apply_penalty' => false, 'decided_by' => 1, 'decided_at' => '2026-12-24 08:00:00',
        ]);

        $this->processAt('2026-12-24 08:01:00');

        $rental->refresh();
        $this->assertSame(['2026-12-24', 'admin'], [$rental->end_date->toDateString(), $rental->stopped_by]);
        $this->assertSame([200000], $this->refunds());
        $this->assertEquals(369000, $rental->driver->fresh()->current_balance);
    }
}
