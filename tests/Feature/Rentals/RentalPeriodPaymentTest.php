<?php

namespace Tests\Feature\Rentals;

use App\Events\PaymentStatusUpdated;
use App\Events\RentalStatusUpdated;
use App\Jobs\ProcessRefund;
use App\Jobs\SendSms;
use App\Models\Customer;
use App\Models\DriverNotification;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Rental;
use App\Models\RentalPeriod;
use App\Payments\Data\GatewayPaymentStatus;
use App\Payments\PaymentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Location de 17 jours du 15 au 31 décembre 2026 : périodes de 374 000, 350 000 et 150 000. */
class RentalPeriodPaymentTest extends TestCase
{
    use CreatesRentals;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendSms::class, ProcessRefund::class]);
        Event::fake([RentalStatusUpdated::class, PaymentStatusUpdated::class]);
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->openMarketplace();
        $this->fakeGoogle();
        $this->customer = $this->rentalCustomer();
    }

    /** Réservée, période 1 payée, acceptée et livrée ; l'horloge est au 18 décembre. */
    private function ongoing(): Rental
    {
        $id = $this->book($this->listing(['max_days' => null]), $this->customer, ['end_date' => '2026-12-31', 'expected_total' => 874000])
            ->assertOk()->json('data.id');
        $rental = Rental::findOrFail($id);
        $this->confirm($this->payPeriod($rental, 1)->assertOk()->json('data.id'));
        $rental->update(['status' => Rental::ONGOING, 'delivered_at' => '2026-12-15 08:00:00']);
        Carbon::setTestNow('2026-12-18 10:00:00');

        return $rental->fresh();
    }

    private function payPeriod(Rental $rental, int $sequence): TestResponse
    {
        return $this->actingAs($this->customer, 'api-customers')
            ->putJson("/api/v1/rentals/{$rental->id}/periods/{$sequence}/pay", ['payment_method' => 'wave']);
    }

    private function confirm(int $paymentId): void
    {
        $payment = Payment::findOrFail($paymentId);
        app(PaymentService::class)->applyStatus($payment, new GatewayPaymentStatus(
            GatewayPaymentStatus::SUCCESSFUL, (int) $payment->amount, '+2250700000001', 'wave',
        ));
    }

    private function period(Rental $rental, int $sequence): RentalPeriod
    {
        return $rental->periods()->where('sequence', $sequence)->sole();
    }

    /** @test */
    public function the_first_period_is_paid_through_the_booking()
    {
        $rental = $this->ongoing();

        $first = $this->period($rental, 1);
        $this->assertSame([RentalPeriod::PAID, $rental->payment_id], [$first->status, $first->payment_id]);
        $this->assertSame(374000, (int) Payment::findOrFail($first->payment_id)->amount);
    }

    /** @test */
    public function customer_pays_the_second_period()
    {
        $rental = $this->ongoing();
        $notifications = DriverNotification::where('driver_id', $rental->driver_id)->count();

        $paymentId = $this->payPeriod($rental, 2)->assertOk()->json('data.id');
        $this->assertSame(350000, (int) Payment::findOrFail($paymentId)->amount);
        $this->confirm($paymentId);

        $second = $this->period($rental, 2);
        $this->assertSame([RentalPeriod::PAID, $paymentId], [$second->status, $second->payment_id]);
        $this->assertSame(Rental::ONGOING, $rental->fresh()->status);
        $this->assertSame($notifications + 1, DriverNotification::where('driver_id', $rental->driver_id)->count());
        $this->assertSame(0, PaymentRefund::count());
    }

    /** @test */
    public function the_second_period_is_paid_in_test_amount_mode()
    {
        $rental = $this->ongoing();
        config(['payments.test_amount' => 10]);

        $paymentId = $this->payPeriod($rental, 2)->assertOk()->json('data.id');
        $this->assertSame(10, (int) Payment::findOrFail($paymentId)->amount);
        $this->confirm($paymentId);

        $second = $this->period($rental, 2);
        $this->assertSame([RentalPeriod::PAID, $paymentId], [$second->status, $second->payment_id]);
        $this->assertSame('PAID', $second->invoice->status);
        $this->assertSame(0, PaymentRefund::count());
    }

    /** @test */
    public function period_three_cannot_be_paid_before_period_two()
    {
        $rental = $this->ongoing();

        $this->payPeriod($rental, 3)->assertStatus(400)->assertJsonPath('message', "Payez d'abord la période précédente");
    }

    /** @test */
    public function period_cannot_be_paid_after_its_deadline()
    {
        $rental = $this->ongoing();
        Carbon::setTestNow('2026-12-21 18:01:00');

        $this->payPeriod($rental, 2)->assertStatus(400)->assertJsonPath('message', 'Le délai de paiement est dépassé');
    }

    /** @test */
    public function a_paid_period_cannot_be_paid_again()
    {
        $rental = $this->ongoing();

        $this->payPeriod($rental, 1)->assertStatus(400)->assertJsonPath('message', 'Cette période est déjà payée');
        $this->payPeriod($rental, 9)->assertStatus(404);
    }

    /** @test */
    public function payment_for_a_cancelled_period_is_refunded_in_full()
    {
        $rental = $this->ongoing();
        $paymentId = $this->payPeriod($rental, 2)->assertOk()->json('data.id');
        // La location a pris fin pendant que le client payait
        $this->period($rental, 2)->update(['status' => RentalPeriod::CANCELLED]);

        $this->confirm($paymentId);

        $second = $this->period($rental, 2);
        $this->assertSame([RentalPeriod::CANCELLED, $paymentId, 350000], [$second->status, $second->payment_id, $second->refund_amount]);
        $this->assertSame(350000, (int) PaymentRefund::where('payment_id', $paymentId)->sole()->amount);
    }

    /** @test */
    public function replayed_webhook_has_one_effect()
    {
        $rental = $this->ongoing();
        $paymentId = $this->payPeriod($rental, 2)->json('data.id');
        $notifications = DriverNotification::where('driver_id', $rental->driver_id)->count();

        $this->confirm($paymentId);
        $this->confirm($paymentId);

        $this->assertSame($notifications + 1, DriverNotification::where('driver_id', $rental->driver_id)->count());
        $this->assertSame(RentalPeriod::PAID, $this->period($rental, 2)->status);
    }

    /** @test */
    public function only_the_customer_pays_his_periods()
    {
        $rental = $this->ongoing();

        $this->actingAs($this->rentalCustomer(), 'api-customers')
            ->putJson("/api/v1/rentals/{$rental->id}/periods/2/pay", ['payment_method' => 'wave'])->assertStatus(404);
    }
}
