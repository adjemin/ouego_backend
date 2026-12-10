<?php

namespace Tests\Feature\Rentals;

use App\Jobs\ProcessRefund;
use App\Jobs\SendSms;
use Illuminate\Support\Facades\Bus;
use Tests\Support\CreatesRentals;
use Tests\Support\DrivesLongRentals;
use Tests\TestCase;

/** Échéancier, récapitulatif et versements tels que les apps les reçoivent. */
class RentalScheduleResourceTest extends TestCase
{
    use CreatesRentals;
    use DrivesLongRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendSms::class, ProcessRefund::class]);
    }

    /** @test */
    public function summary_matches_the_seventeen_day_example()
    {
        $rental = $this->longRental();

        $this->actingAs($rental->customer, 'api-customers')->getJson("/api/v1/rentals/{$rental->id}")->assertOk()
            ->assertJsonPath('data.summary', ['total' => 874000, 'paid' => 374000, 'remaining' => 500000, 'refunded' => 0])
            ->assertJsonPath('data.cancellation_policy', 'standard')
            ->assertJsonCount(3, 'data.periods')
            ->assertJsonPath('data.periods.0.status', 'PAID')
            ->assertJsonPath('data.periods.0.is_payable', false)
            ->assertJsonPath('data.periods.1.amount', 350000)
            ->assertJsonPath('data.periods.1.start_date', '2026-12-22')
            ->assertJsonPath('data.periods.1.due_at', '2026-12-21T18:00:00.000000Z')
            ->assertJsonPath('data.periods.1.is_payable', true)
            // La période 3 attend le paiement de la 2
            ->assertJsonPath('data.periods.2.is_payable', false)
            ->assertJsonPath('data.stop', null)
            ->assertJsonPath('data.extensions', []);
    }

    /** @test */
    public function driver_sees_periods_without_due_dates_and_payouts()
    {
        $rental = $this->deliveredLongRental();
        $this->confirmPayment($this->payPeriod($rental, 2));
        $this->processAt('2026-12-23 09:00:00');

        $response = $this->actingAs($rental->driver, 'api-drivers')->getJson("/api/v1/drivers/rentals/{$rental->id}")->assertOk()
            ->assertJsonCount(3, 'data.periods')
            ->assertJsonPath('data.periods.1.status', 'PAID')
            ->assertJsonPath('data.payouts.0.sequence', 1)
            ->assertJsonPath('data.payouts.0.amount', 369000)
            ->assertJsonPath('data.stop_request', null);

        $this->assertArrayNotHasKey('due_at', $response->json('data.periods.0'));
        $this->assertArrayNotHasKey('summary', $response->json('data'));
    }
}
