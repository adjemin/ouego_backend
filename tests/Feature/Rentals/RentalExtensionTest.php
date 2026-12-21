<?php

namespace Tests\Feature\Rentals;

use App\Jobs\ProcessRefund;
use App\Jobs\SendSms;
use App\Models\CustomerNotification;
use App\Models\DriverNotification;
use App\Models\Invoice;
use App\Models\Rental;
use App\Models\RentalExtension;
use App\Models\RentalPeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\Support\DrivesLongRentals;
use Tests\TestCase;

/** 17 jours du 15 au 31 décembre, livrée ; prolongation demandée le 24 décembre. */
class RentalExtensionTest extends TestCase
{
    use CreatesRentals;
    use DrivesLongRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendSms::class, ProcessRefund::class]);
    }

    private function delivered(array $listing = []): Rental
    {
        $rental = $this->deliveredLongRental($listing);
        $this->confirmPayment($this->payPeriod($rental, 2));
        Carbon::setTestNow('2026-12-24 09:00:00');

        return $rental->fresh();
    }

    private function extend(Rental $rental, string $end, int $amount): TestResponse
    {
        return $this->actingAs($rental->customer, 'api-customers')
            ->postJson("/api/v1/rentals/{$rental->id}/extensions", ['end_date' => $end, 'expected_amount' => $amount]);
    }

    private function answer(Rental $rental, string $action): TestResponse
    {
        $extension = RentalExtension::where('rental_id', $rental->id)->latest('id')->firstOrFail();

        return $this->actingAs($rental->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/rentals/{$rental->id}/extensions/{$extension->id}/{$action}");
    }

    /** @test */
    public function extension_completes_the_unpaid_last_period()
    {
        $rental = $this->delivered();

        $this->extend($rental, '2027-01-03', 150000)->assertOk()
            ->assertJsonPath('data.extensions.0.status', 'PENDING')
            ->assertJsonPath('data.extensions.0.amount', 150000);
        $this->assertSame(1, DriverNotification::where(['driver_id' => $rental->driver_id, 'title' => 'Demande de prolongation'])->count());

        $this->answer($rental, 'accept')->assertOk();

        $rental->refresh();
        $this->assertSame(['2027-01-03', 20, 1024000, 1019000], [$rental->end_date->toDateString(), $rental->days, $rental->total_amount, $rental->driver_amount]);
        $third = $this->period($rental, 3);
        $this->assertSame(['2027-01-03', 6, 300000, RentalPeriod::UNPAID], [$third->end_date->toDateString(), $third->days, $third->amount, $third->status]);
        $this->assertSame(3, $rental->periods()->count());
        $this->assertEquals(300000, Invoice::findOrFail($third->invoice_id)->total);
        $this->assertSame([5000, 24000], [$rental->commission_amount, (int) $rental->periods()->sum('delivery_amount')]);
        $this->assertSame(1, CustomerNotification::where(['customer_id' => $rental->customer_id, 'title' => 'Prolongation acceptée'])->count());
    }

    /** @test */
    public function extension_at_a_new_price_creates_its_own_period()
    {
        $rental = $this->delivered();
        $rental->listing->update(['day_price' => 60000]);

        $this->extend($rental, '2027-01-03', 180000)->assertOk();
        $this->answer($rental, 'accept')->assertOk();

        $periods = $rental->periods()->get();
        $this->assertSame([374000, 350000, 150000, 180000], $periods->pluck('amount')->all());
        $this->assertSame('2027-01-01', $periods[3]->start_date->toDateString());
        $this->assertSame('2026-12-31 18:00:00', $periods[3]->due_at->toDateTimeString());
    }

    /** @test */
    public function extension_after_paid_last_period_creates_a_new_period()
    {
        $rental = $this->delivered();
        $this->confirmPayment($this->payPeriod($rental, 3));
        Carbon::setTestNow('2026-12-31 17:00:00');

        $this->extend($rental, '2027-01-03', 150000)->assertOk();
        $this->answer($rental, 'accept')->assertOk();

        $fourth = $this->period($rental, 4);
        $this->assertSame([3, 150000], [$fourth->days, $fourth->amount]);
        // Acceptée après 16h : le client a encore 2 h pour payer
        $this->assertSame('2026-12-31 19:00:00', $fourth->due_at->toDateTimeString());
    }

    /** @test */
    public function extension_beyond_max_days_is_refused()
    {
        $rental = $this->delivered(['max_days' => 20]);

        $this->extend($rental, '2027-01-04', 200000)->assertStatus(400)
            ->assertJsonPath('message', 'Le chauffeur accepte 20 jours au plus');
    }

    /** @test */
    public function second_pending_extension_is_refused()
    {
        $rental = $this->delivered();
        $this->extend($rental, '2027-01-01', 50000)->assertOk();

        $this->extend($rental, '2027-01-02', 100000)->assertStatus(400)
            ->assertJsonPath('message', 'Une demande de prolongation attend déjà la réponse du chauffeur');
    }

    /** @test */
    public function expected_amount_mismatch_returns_409()
    {
        $rental = $this->delivered();

        $this->extend($rental, '2027-01-03', 1)->assertStatus(409)->assertJsonPath('data.amount', 150000);
        $this->assertSame(0, RentalExtension::count());
    }

    /** @test */
    public function the_new_end_must_be_after_the_current_end()
    {
        $rental = $this->delivered();

        $this->extend($rental, '2026-12-31', 0)->assertStatus(422);
    }

    /** @test */
    public function pending_extension_holds_the_days()
    {
        $rental = $this->delivered();
        $this->extend($rental, '2027-01-03', 150000)->assertOk();
        $other = fn () => $this->book($rental->listing, $this->rentalCustomer(), ['start_date' => '2027-01-02', 'end_date' => '2027-01-04']);

        $other()->assertStatus(409);

        $this->answer($rental, 'refuse')->assertOk();
        $this->assertSame(RentalExtension::REFUSED, RentalExtension::sole()->status);
        $this->assertSame('2026-12-31', $rental->fresh()->end_date->toDateString());
        $other()->assertOk();
    }

    /** @test */
    public function busy_days_cannot_be_requested()
    {
        $rental = $this->delivered();
        $rental->listing->unavailabilities()->create(['start_date' => '2027-01-02', 'end_date' => '2027-01-02']);

        $this->extend($rental, '2027-01-03', 150000)->assertStatus(409)
            ->assertJsonPath('message', "Le véhicule n'est pas libre à ces dates");
    }

    /** @test */
    public function extension_expires_after_two_hours()
    {
        $rental = $this->delivered();
        $this->extend($rental, '2027-01-03', 150000)->assertOk();

        $this->processAt('2026-12-24 10:59:00');
        $this->assertSame(RentalExtension::PENDING, RentalExtension::sole()->status);
        $this->processAt('2026-12-24 11:01:00');
        $this->assertSame(RentalExtension::EXPIRED, RentalExtension::sole()->status);
        $this->answer($rental, 'accept')->assertStatus(400);
    }

    /** @test */
    public function customer_cancels_pending_extension()
    {
        $rental = $this->delivered();
        $this->extend($rental, '2027-01-03', 150000)->assertOk();
        $extension = RentalExtension::sole();

        $this->actingAs($rental->customer, 'api-customers')
            ->putJson("/api/v1/rentals/{$rental->id}/extensions/{$extension->id}/cancel")->assertOk();

        $this->assertSame(RentalExtension::CANCELLED, $extension->fresh()->status);
        $this->answer($rental, 'accept')->assertStatus(400);
    }

    /** @test */
    public function extension_period_over_the_cap_is_refused()
    {
        $rental = $this->delivered();
        $this->confirmPayment($this->payPeriod($rental, 3));
        $rental->listing->update(['day_price' => 400000]);

        // 7 jours à 400 000 : 2 800 000, au-dessus du plafond de 2 000 000
        $this->extend($rental, '2027-01-07', 2800000)->assertStatus(400)
            ->assertJsonPath('message', 'Montant trop élevé pour le paiement en ligne : demandez moins de jours');
        $this->assertSame(0, RentalExtension::count());
    }

    /** @test */
    public function only_an_ongoing_rental_can_be_extended()
    {
        $rental = $this->longRental();

        $this->extend($rental, '2027-01-03', 150000)->assertStatus(400)
            ->assertJsonPath('message', "Cette location n'est pas en cours");
    }

    /** Après un arrêt, les jours au-delà ont été remboursés : les reprendre paierait deux fois le chauffeur. */
    /** @test */
    public function extension_is_refused_after_a_stop()
    {
        $rental = $this->delivered();
        $shown = $this->actingAs($rental->customer, 'api-customers')->getJson("/api/v1/rentals/{$rental->id}")->json('data.stop_refund');
        $this->actingAs($rental->customer, 'api-customers')
            ->putJson("/api/v1/rentals/{$rental->id}/stop", ['reason' => 'Fin du chantier', 'expected_refund' => $shown])->assertOk();

        $this->extend($rental, '2026-12-28', 200000)->assertStatus(400)
            ->assertJsonPath('message', 'Cette location ne peut plus être prolongée');
    }

    /** @test */
    public function stop_cancels_a_pending_extension()
    {
        $rental = $this->delivered();
        $this->extend($rental, '2027-01-03', 150000)->assertOk();
        $shown = $this->actingAs($rental->customer, 'api-customers')->getJson("/api/v1/rentals/{$rental->id}")->json('data.stop_refund');

        $this->actingAs($rental->customer, 'api-customers')
            ->putJson("/api/v1/rentals/{$rental->id}/stop", ['reason' => 'Fin du chantier', 'expected_refund' => $shown])->assertOk();

        $this->assertSame(RentalExtension::CANCELLED, RentalExtension::sole()->status);
        $this->answer($rental, 'accept')->assertStatus(400);
    }

    /** @test */
    public function extension_is_refused_after_an_unpaid_end()
    {
        $rental = $this->delivered();
        $this->processAt('2026-12-28 18:01:00');
        $this->assertSame('2026-12-28', $rental->fresh()->end_date->toDateString());

        Carbon::setTestNow('2026-12-28 19:00:00');
        $this->extend($rental, '2027-01-03', 300000)->assertStatus(400)
            ->assertJsonPath('message', 'Cette location ne peut plus être prolongée');
    }

    /** @test */
    public function night_extension_accepted_after_midnight_can_be_paid()
    {
        $rental = $this->deliveredLongRental(['night_price' => 40000], 'night');
        Carbon::setTestNow('2026-12-21 09:00:00');
        $this->confirmPayment($this->payPeriod($rental, 2));
        $this->confirmPayment($this->payPeriod($rental, 3));

        Carbon::setTestNow('2027-01-01 02:00:00');
        $this->extend($rental, '2027-01-03', 120000)->assertOk();
        Carbon::setTestNow('2027-01-01 02:30:00');
        $this->answer($rental, 'accept')->assertOk();

        $this->assertSame('2027-01-01 04:30:00', $this->period($rental, 4)->due_at->toDateTimeString());
        $this->payPeriodResponse($rental, 4)->assertOk();
        $this->processAt('2027-01-01 02:31:00');
        $this->assertSame(RentalPeriod::UNPAID, $this->period($rental, 4)->status);
    }

    /** Une période dont un paiement a déjà été lancé garde son montant : un paiement tardif ne paierait que l'ancien. */
    /** @test */
    public function a_period_with_a_payment_attempt_is_not_grown()
    {
        $rental = $this->delivered();
        $paymentId = $this->payPeriod($rental, 3);
        \App\Models\Payment::whereKey($paymentId)->update(['status' => \App\Models\Payment::STATUS_EXPIRED]);

        $this->extend($rental, '2027-01-03', 150000)->assertOk();
        $this->answer($rental, 'accept')->assertOk();

        $this->assertSame([3, 150000], [$this->period($rental, 3)->days, $this->period($rental, 3)->amount]);
        $this->assertSame([3, 150000], [$this->period($rental, 4)->days, $this->period($rental, 4)->amount]);
    }
}
