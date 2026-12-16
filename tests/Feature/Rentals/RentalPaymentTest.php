<?php

namespace Tests\Feature\Rentals;

use App\Events\PaymentStatusUpdated;
use App\Events\RentalStatusUpdated;
use App\Jobs\ProcessRefund;
use App\Jobs\SendSms;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\DriverNotification;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Payments\Data\GatewayPaymentStatus;
use App\Payments\Data\GatewayRefundResult;
use App\Payments\PaymentService;
use App\Services\DriverAssignmentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\Support\FakePaymentGateway;
use Tests\TestCase;

class RentalPaymentTest extends TestCase
{
    use CreatesRentals;

    private FakePaymentGateway $gateway;

    private Customer $customer;

    private RentalListing $listing;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendSms::class]);
        Event::fake([RentalStatusUpdated::class, PaymentStatusUpdated::class]);
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->gateway = $this->openMarketplace();
        $this->fakeGoogle(12);
        $this->customer = $this->rentalCustomer();
        $this->listing = $this->listing();
    }

    /** Réservée le premier jour avant l'ouverture du chantier, encore payable tard le soir (paiement long chez l'opérateur). */
    private function bookedOnTheFirstDay(string $now): Rental
    {
        Carbon::setTestNow('2026-12-15 13:00:00');
        $rental = $this->booked(['start_time' => '14:00']);
        $rental->update(['payment_expires_at' => '2026-12-16 00:30:00']);
        Carbon::setTestNow($now);

        return $rental;
    }

    private function booked(array $data = []): Rental
    {
        return Rental::findOrFail($this->book($this->listing, $this->customer, $data)->assertOk()->json('data.id'));
    }

    private function pay(Rental $rental, ?Customer $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->customer, 'api-customers')
            ->putJson("/api/v1/rentals/{$rental->id}/pay", ['payment_method' => 'wave']);
    }

    private function confirm(int $paymentId): void
    {
        $payment = Payment::findOrFail($paymentId);
        app(PaymentService::class)->applyStatus($payment, new GatewayPaymentStatus(
            GatewayPaymentStatus::SUCCESSFUL, (int) $payment->amount, '+2250700000001', 'wave',
        ));
    }

    private function accept(Rental $rental, array $data = []): TestResponse
    {
        return $this->actingAs($rental->driver, 'api-drivers')->putJson("/api/v1/drivers/rentals/{$rental->id}/accept", $data);
    }

    /** @test */
    public function a_successful_payment_requests_the_driver()
    {
        $rental = $this->booked();
        $paymentId = $this->pay($rental)->assertOk()->assertJsonPath('data.amount', 174000)->json('data.id');

        Carbon::setTestNow('2026-12-09 10:10:00');
        $this->confirm($paymentId);
        $this->confirm($paymentId);

        $rental->refresh();
        $this->assertSame(Rental::REQUESTED, $rental->status);
        $this->assertSame($paymentId, $rental->payment_id);
        $this->assertSame('2026-12-09 12:10:00', $rental->respond_by->toDateTimeString());
        $this->assertSame(Invoice::PAID, $rental->invoice->status);
        $this->assertSame(1, DriverNotification::where(['driver_id' => $rental->driver_id, 'type' => 'rentals', 'data_id' => $rental->id])->count());
        Bus::assertDispatchedTimes(SendSms::class, 1);
        Bus::assertDispatched(SendSms::class, fn ($sms) => $sms->phoneNumber === '+'.$rental->driver->phone
            && str_contains($sms->message, '15/12') && str_contains($sms->message, '169 000'));
        Event::assertDispatchedTimes(RentalStatusUpdated::class, 1);
        Event::assertDispatched(RentalStatusUpdated::class, fn ($e) => $e->broadcastWith() === [
            'rental_id' => $rental->id, 'reference' => $rental->reference, 'status' => 'REQUESTED',
        ] && array_map(fn ($c) => $c->name, $e->broadcastOn()) === ["private-customers.{$rental->customer_id}", "private-drivers.{$rental->driver_id}"]);
        Event::assertDispatched(PaymentStatusUpdated::class, fn ($e) => $e->payload['rental_id'] === $rental->id && $e->payload['order_id'] === null);
    }

    /** @test */
    public function a_rental_payment_never_touches_the_order_with_the_same_id()
    {
        $this->mock(DriverAssignmentService::class)->shouldNotReceive('sendInvitations');
        $rental = $this->booked();
        $order = Order::factory()->create(['id' => $rental->id, 'customer_id' => $this->customer->id, 'status' => Order::INITIATED, 'is_completed' => false]);
        $before = $order->fresh()->getAttributes();

        $this->confirm($this->pay($rental)->json('data.id'));

        $this->assertSame($before, $order->fresh()->getAttributes());
        $this->assertSame(Rental::REQUESTED, $rental->fresh()->status);
    }

    /** @test */
    public function pay_is_refused_after_30_minutes_or_for_someone_else()
    {
        $rental = $this->booked();
        $this->pay($rental, $this->rentalCustomer())->assertNotFound();

        Carbon::setTestNow('2026-12-09 10:30:01');
        $this->pay($rental)->assertStatus(400)->assertJsonPath('message', 'Le délai de paiement est dépassé');
        $this->assertSame(0, Payment::count());
    }

    /** @test */
    public function a_rental_is_paid_once()
    {
        $rental = $this->booked();
        $this->confirm($this->pay($rental)->json('data.id'));

        $this->pay($rental)->assertStatus(400)->assertJsonPath('message', 'Cette réservation ne peut plus être payée');
    }

    /** @test */
    public function the_operator_errors_are_explained()
    {
        $rental = $this->booked();
        $this->gateway->willFailCreate();

        $this->pay($rental)->assertStatus(502);
        $this->assertSame(Rental::PAYMENT_PENDING, $rental->fresh()->status);
    }

    /** @test */
    public function a_payment_confirmed_after_cancellation_is_fully_refunded()
    {
        $this->gateway->willReturnRefund(new GatewayRefundResult(PaymentRefund::SUCCESSFUL, 'r-1'));
        $rental = $this->booked();
        $paymentId = $this->pay($rental)->json('data.id');
        $rental->update(['status' => Rental::CANCELLED, 'cancelled_by' => 'system', 'refund_amount' => 0]);

        $this->confirm($paymentId);
        $this->confirm($paymentId);

        $refund = PaymentRefund::sole();
        $this->assertSame([174000, $paymentId, null], [(int) $refund->amount, (int) $refund->payment_id, $refund->order_id]);
        $rental->refresh();
        $this->assertSame([Rental::CANCELLED, 174000, $paymentId], [$rental->status, $rental->refund_amount, $rental->payment_id]);
        $this->assertSame(Invoice::REFUNDED, $rental->invoice->status);
        $this->assertSame(1, CustomerNotification::where([
            'title' => 'Remboursement effectué', 'type' => 'rentals', 'data_id' => $rental->id,
        ])->count());
        Bus::assertNotDispatched(SendSms::class);
    }

    /** @test */
    public function a_payment_confirmed_after_the_first_day_cancels_and_refunds()
    {
        $rental = $this->bookedOnTheFirstDay('2026-12-15 23:50:00');
        $paymentId = $this->pay($rental)->assertOk()->json('data.id');

        Carbon::setTestNow('2026-12-16 00:01:00');
        $this->confirm($paymentId);

        $rental->refresh();
        $this->assertSame([Rental::CANCELLED, 'system', 174000], [$rental->status, $rental->cancelled_by, $rental->refund_amount]);
        $this->assertSame(174000, (int) PaymentRefund::sole()->amount);
        Bus::assertNotDispatched(SendSms::class);
        $this->assertSame(0, DriverNotification::count());
    }

    /** @test */
    public function a_payment_cannot_start_after_the_first_day()
    {
        $rental = $this->bookedOnTheFirstDay('2026-12-15 23:50:00');

        Carbon::setTestNow('2026-12-16 00:01:00');
        $this->pay($rental)->assertStatus(400)->assertJsonPath('message', 'Le délai de paiement est dépassé');
    }

    /** @test */
    public function respond_by_never_exceeds_the_first_day()
    {
        $rental = $this->bookedOnTheFirstDay('2026-12-15 23:30:00');
        $this->confirm($this->pay($rental)->json('data.id'));

        $this->assertSame('2026-12-15 23:59:59', $rental->fresh()->respond_by->toDateTimeString());
    }

    /** @test */
    public function the_driver_accepts()
    {
        $rental = $this->paidRental(Rental::REQUESTED);

        $this->accept($rental, ['designated_driver_name' => 'Koffi Yao', 'designated_driver_phone' => '07 08 09 10 11'])
            ->assertOk()->assertJsonPath('data.status', 'CONFIRMED');

        $rental->refresh();
        $this->assertSame(['Koffi Yao', '+2250708091011'], [$rental->designated_driver_name, $rental->designated_driver_phone]);
        $this->assertNotNull($rental->confirmed_at);
        $this->assertSame(1, CustomerNotification::where(['customer_id' => $rental->customer_id, 'type' => 'rentals', 'data_id' => $rental->id])->count());
        $this->accept($rental)->assertStatus(400);
    }

    /** @test */
    public function a_designated_driver_needs_a_name_and_a_valid_phone()
    {
        $rental = $this->paidRental(Rental::REQUESTED);

        $this->accept($rental, ['designated_driver_name' => 'Koffi'])->assertStatus(422);
        $this->accept($rental, ['designated_driver_phone' => '0708091011'])->assertStatus(422);
        $this->accept($rental, ['designated_driver_name' => 'Koffi', 'designated_driver_phone' => '12'])->assertStatus(422);
        $this->assertSame(Rental::REQUESTED, $rental->fresh()->status);
    }

    /** @test */
    public function a_late_or_foreign_acceptance_is_refused()
    {
        $rental = $this->paidRental(Rental::REQUESTED);
        $this->actingAs($this->rentalDriver(), 'api-drivers')->putJson("/api/v1/drivers/rentals/{$rental->id}/accept")->assertNotFound();

        Carbon::setTestNow($rental->respond_by->copy()->addSecond());
        $this->accept($rental)->assertStatus(400)->assertJsonPath('message', 'Le délai de réponse est dépassé');
        $this->assertSame(Rental::REQUESTED, $rental->fresh()->status);
    }

    /** @test */
    public function accept_rechecks_availability()
    {
        $rental = $this->paidRental(Rental::REQUESTED);
        $order = Order::factory()->create([
            'driver_id' => $rental->driver_id, 'status' => Order::PERFORMER_FOUND, 'is_location' => true,
            'is_draft' => false, 'is_completed' => false, 'order_date' => now(),
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'service_slug' => 'location', 'meta_data' => [], 'quantity' => 1,
            'location_start_date' => '2027-01-12', 'location_end_date' => '2027-01-25',
        ]);

        $this->accept($rental)->assertStatus(409);
        $this->assertSame(Rental::REQUESTED, $rental->fresh()->status);
    }

    /** @test */
    public function a_longer_turnaround_set_later_does_not_block_the_acceptance()
    {
        $rental = $this->paidRental(Rental::REQUESTED);
        $this->rental(Rental::CONFIRMED, ['rental_listing_id' => $rental->rental_listing_id, 'start_date' => '2027-01-13', 'end_date' => '2027-01-14']);
        $rental->listing->update(['turnaround_days' => 3]);

        $this->accept($rental)->assertOk();
    }
}
