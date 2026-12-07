<?php

namespace Tests\Feature\Rentals;

use App\Models\CustomerNotification;
use App\Models\DriverNotification;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Rental;
use App\Models\RentalHistory;
use App\Models\RentalListing;
use App\Models\RentalPayout;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Chaque cas lance la commande deux fois : le second passage ne doit rien changer. */
class ProcessRentalsTest extends TestCase
{
    use CreatesRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-20 10:00:00');
        $this->openMarketplace();
    }

    private function process(?string $at = null): void
    {
        if ($at) {
            Carbon::setTestNow($at);
        }
        $this->artisan('rentals:process')->assertSuccessful();
        $this->artisan('rentals:process')->assertSuccessful();
    }

    private function assertAlertedOnce(Rental $rental): void
    {
        Log::shouldHaveReceived('critical')->withArgs(fn ($message, $context = []) => ($context['rental_id'] ?? null) === $rental->id)->once();
    }

    /** @test */
    public function an_unpaid_rental_is_cancelled_after_30_minutes()
    {
        $rental = $this->rental(Rental::PAYMENT_PENDING);

        $this->process('2026-12-20 10:30:00');
        $this->assertSame(Rental::PAYMENT_PENDING, $rental->fresh()->status);

        $this->process('2026-12-20 10:30:01');
        $this->assertSame([Rental::CANCELLED, 'system'], [$rental->fresh()->status, $rental->fresh()->cancelled_by]);
        $this->assertSame(1, CustomerNotification::count());
        $this->assertSame(0, DriverNotification::count());
    }

    /** @test */
    public function a_payment_still_open_keeps_the_rental()
    {
        $rental = $this->rental(Rental::PAYMENT_PENDING);
        $invoice = Invoice::create(['rental_id' => $rental->id, 'reference' => 'RENTAL-1', 'order_source' => 'rentals', 'customer_id' => $rental->customer_id, 'total' => 174000, 'status' => Invoice::UNPAID]);
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'user_id' => $rental->customer_id, 'payment_method_code' => 'wave',
            'payment_reference' => Payment::generateReference(), 'amount' => 174000, 'currency_code' => 'XOF',
            'status' => Payment::STATUS_PENDING, 'provider' => 'fake', 'expires_at' => now()->addMinutes(55),
        ]);

        $this->process('2026-12-20 10:50:00');
        $this->assertSame(Rental::PAYMENT_PENDING, $rental->fresh()->status);

        $payment->update(['status' => Payment::STATUS_FAILED]);
        $this->process();
        $this->assertSame(Rental::CANCELLED, $rental->fresh()->status);
    }

    /** @test */
    public function a_request_without_answer_is_refunded()
    {
        $rental = $this->paidRental(Rental::REQUESTED);

        $this->process('2026-12-20 12:00:01');

        $this->assertSame(Rental::CANCELLED, $rental->fresh()->status);
        $this->assertSame(174000, (int) PaymentRefund::sole()->amount);
        $this->assertSame(1, DriverNotification::count());
    }

    /** @test */
    public function a_missing_refund_is_created()
    {
        $rental = $this->paidRental(Rental::CANCELLED, ['refund_amount' => 129000, 'cancelled_by' => 'customer']);

        $this->process();

        $refund = PaymentRefund::sole();
        $this->assertSame([129000, $rental->payment_id], [(int) $refund->amount, (int) $refund->payment_id]);
    }

    /** @test */
    public function a_vehicle_never_delivered_alerts_then_refunds()
    {
        Log::spy();
        $rental = $this->paidRental(Rental::CONFIRMED);

        $this->process('2027-01-10 23:59:00');
        Log::shouldNotHaveReceived('critical');

        $this->process('2027-01-11 00:00:00');
        $this->assertAlertedOnce($rental);
        $this->assertSame(Rental::CONFIRMED, $rental->fresh()->status);

        $this->process('2027-01-13 00:00:00');
        $this->assertSame([Rental::CANCELLED, 174000], [$rental->fresh()->status, $rental->fresh()->refund_amount]);
        $this->assertSame(174000, (int) PaymentRefund::sole()->amount);
        $this->assertSame(0, RentalPayout::count());
    }

    /** @test */
    public function an_undeclared_return_finishes_24_hours_after_the_end()
    {
        Log::spy();
        $rental = $this->paidRental(Rental::ONGOING);

        $this->process('2027-01-13 23:59:00');
        $this->assertSame(Rental::ONGOING, $rental->fresh()->status);

        $this->process('2027-01-14 00:00:00');
        $this->assertSame(Rental::FINISHED, $rental->fresh()->status);
        $this->assertNull($rental->fresh()->returned_at);
        $this->assertAlertedOnce($rental);
        $payout = RentalPayout::sole();
        $this->assertSame([169000, '2027-01-15 00:00:00'], [$payout->amount, $payout->due_at->toDateTimeString()]);

        $this->process('2027-01-15 00:00:00');
        $this->assertSame(Rental::CLOSED, $rental->fresh()->status);
        $this->assertEquals(169000, $rental->driver->fresh()->current_balance);
    }

    /** @test */
    public function the_reception_is_assumed_after_24_hours()
    {
        $rental = $this->paidRental(Rental::ONGOING, ['delivered_at' => '2027-01-10 08:00:00']);

        $this->process('2027-01-11 07:59:00');
        $this->assertNull($rental->fresh()->received_at);
        $this->process('2027-01-11 08:00:00');
        $this->assertSame('2027-01-11 08:00:00', $rental->fresh()->received_at->toDateTimeString());
        $this->process('2027-01-11 09:00:00');
        $this->assertSame('2027-01-11 08:00:00', $rental->fresh()->received_at->toDateTimeString());
    }

    /** @test */
    public function dashboard_decisions_are_notified_once()
    {
        $published = $this->listing(['status' => RentalListing::PUBLISHED, 'reviewed_at' => now(), 'decision_notified_at' => null]);
        $rejected = $this->listing([
            'status' => RentalListing::REJECTED, 'reviewed_at' => now(), 'decision_notified_at' => null, 'rejection_reason' => 'Photos floues',
        ]);

        $this->process();

        $this->assertSame(1, DriverNotification::where('driver_id', $published->driver_id)->where('type', 'rental_listings')->count());
        $this->assertStringContainsString('Photos floues', DriverNotification::where('driver_id', $rejected->driver_id)->sole()->subtitle);
    }

    /** @test */
    public function an_admin_cancellation_is_refunded_and_notified_once()
    {
        // Écrit par le dashboard
        $rental = $this->paidRental(Rental::CANCELLED, [
            'cancelled_by' => 'admin', 'cancelled_at' => now(), 'cancel_reason' => 'Véhicule en panne', 'refund_amount' => 174000,
        ]);

        $this->process();

        $this->assertSame(174000, (int) PaymentRefund::sole()->amount);
        $this->assertSame(1, CustomerNotification::where('customer_id', $rental->customer_id)->count());
        $this->assertSame(1, DriverNotification::where('driver_id', $rental->driver_id)->count());
        $this->assertNotNull($rental->fresh()->cancel_notified_at);
    }

    /** @test */
    public function one_failing_rental_does_not_stop_the_others()
    {
        $failing = $this->rental(Rental::PAYMENT_PENDING);
        $other = $this->rental(Rental::PAYMENT_PENDING);
        $finished = $this->paidRental(Rental::FINISHED);
        $finished->payouts()->create(['driver_id' => $finished->driver_id, 'amount' => 169000, 'due_at' => now()]);
        RentalHistory::creating(function (RentalHistory $history) use ($failing) {
            if ($history->rental_id === $failing->id) {
                throw new \RuntimeException('Erreur inattendue');
            }
        });

        $this->process('2026-12-20 11:00:00');

        $this->assertSame(Rental::PAYMENT_PENDING, $failing->fresh()->status);
        $this->assertSame(Rental::CANCELLED, $other->fresh()->status);
        $this->assertSame(Rental::CLOSED, $finished->fresh()->status);
    }
}
