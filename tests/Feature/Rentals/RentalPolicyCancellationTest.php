<?php

namespace Tests\Feature\Rentals;

use App\Jobs\ProcessRefund;
use App\Jobs\SendSms;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Rental;
use App\Models\RentalPayout;
use App\Models\RentalPeriod;
use App\Models\Setting;
use App\Payments\Data\GatewayPaymentStatus;
use App\Payments\PaymentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Barème par paliers, et anciennes politiques des réservations existantes ; pour une longue location, le pourcentage porte sur la période 1. */
class RentalPolicyCancellationTest extends TestCase
{
    use CreatesRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendSms::class, ProcessRefund::class]);
        Carbon::setTestNow('2026-12-20 10:00:00');
        $this->openMarketplace();
    }

    private function cancel(Rental $rental): TestResponse
    {
        $shown = $this->actingAs($rental->customer, 'api-customers')->getJson("/api/v1/rentals/{$rental->id}")->json('data.cancellation_refund');

        return $this->actingAs($rental->customer, 'api-customers')
            ->putJson("/api/v1/rentals/{$rental->id}/cancel", ['expected_refund' => $shown]);
    }

    /**
     * Location du 10 au 12 janvier 2027, 150 000 + 24 000 de livraison, commission 5 000.
     *
     * @test
     * @dataProvider thresholds
     */
    public function each_policy_has_its_threshold_and_share(string $policy, string $at, int $refund, int $driver)
    {
        $rental = $this->paidRental(Rental::CONFIRMED, ['cancellation_policy' => $policy]);
        Carbon::setTestNow($at);

        $this->cancel($rental)->assertOk();

        $rental->refresh();
        $this->assertSame($refund, $rental->refund_amount);
        $this->assertSame($refund, $rental->periods()->sole()->refund_amount);
        $this->assertSame($driver, (int) RentalPayout::where('rental_id', $rental->id)->sum('amount'));
        $this->assertSame($refund, (int) PaymentRefund::sole()->amount);
    }

    public static function thresholds(): array
    {
        return [
            'paliers, juste avant 7 jours' => ['tiered', '2027-01-02 23:59:00', 174000, 0],
            'paliers, 7 jours' => ['tiered', '2027-01-03 00:00:00', 159000, 10000],
            'paliers, juste avant 48 h' => ['tiered', '2027-01-07 23:59:00', 159000, 10000],
            'paliers, 48 h' => ['tiered', '2027-01-08 00:00:00', 129000, 40000],
            'paliers, juste avant 24 h' => ['tiered', '2027-01-08 23:59:00', 129000, 40000],
            'paliers, 24 h' => ['tiered', '2027-01-09 00:00:00', 99000, 70000],
            'paliers, premier jour sans livraison' => ['tiered', '2027-01-10 12:00:00', 99000, 70000],
            'paliers, jamais livré' => ['tiered', '2027-01-11 00:00:00', 174000, 0],
            'souple, juste avant 24 h' => ['flexible', '2027-01-08 23:59:00', 174000, 0],
            'souple, moins de 24 h' => ['flexible', '2027-01-09 00:01:00', 159000, 10000],
            'standard, juste avant 48 h' => ['standard', '2027-01-07 23:59:00', 174000, 0],
            'standard, moins de 48 h' => ['standard', '2027-01-08 00:01:00', 129000, 40000],
            'stricte, juste avant 7 jours' => ['strict', '2027-01-02 23:59:00', 174000, 0],
            'stricte, moins de 7 jours' => ['strict', '2027-01-03 00:01:00', 99000, 70000],
        ];
    }

    /** Réservée par l'API du 15 au 31 décembre 2026, période 1 payée et acceptée. */
    private function longRental(Customer $customer): Rental
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->fakeGoogle();
        $id = $this->book($this->listing(['max_days' => null]), $customer, ['end_date' => '2026-12-31', 'expected_total' => 874000])
            ->assertOk()->json('data.id');
        $rental = Rental::findOrFail($id);
        $this->confirm($this->payPeriod($rental, 1));
        $this->actingAs($rental->driver, 'api-drivers')->putJson("/api/v1/drivers/rentals/{$rental->id}/accept")->assertOk();

        return $rental->fresh();
    }

    private function payPeriod(Rental $rental, int $sequence): int
    {
        return $this->actingAs($rental->customer, 'api-customers')
            ->putJson("/api/v1/rentals/{$rental->id}/periods/{$sequence}/pay", ['payment_method' => 'wave'])->assertOk()->json('data.id');
    }

    private function confirm(int $paymentId): void
    {
        $payment = Payment::findOrFail($paymentId);
        app(PaymentService::class)->applyStatus($payment, new GatewayPaymentStatus(
            GatewayPaymentStatus::SUCCESSFUL, (int) $payment->amount, '+2250700000001', 'wave',
        ));
    }

    /** @test */
    public function long_rental_policy_applies_to_first_payment_only()
    {
        $rental = $this->longRental($this->rentalCustomer());
        $this->confirm($this->payPeriod($rental, 2));
        Carbon::setTestNow('2026-12-14 00:00:00');

        $this->cancel($rental)->assertOk();

        $periods = $rental->periods()->get();
        // 50 % des 350 000 de la période 1 sont gardés ; la période 2, payée d'avance, est rendue en entier
        $this->assertSame([199000, 350000, 0], $periods->pluck('refund_amount')->all());
        $this->assertSame([RentalPeriod::PAID, RentalPeriod::PAID, RentalPeriod::CANCELLED], $periods->pluck('status')->all());
        $this->assertSame(549000, $rental->fresh()->refund_amount);
        $this->assertSame([199000, 350000], PaymentRefund::orderBy('id')->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(170000, (int) RentalPayout::sole()->amount);
    }

    /** @test */
    public function disabled_fees_refund_new_bookings_in_full()
    {
        Setting::updateOrCreate(['name' => 'RENTAL_CANCELLATION_FEES_ENABLED'], ['value' => '0']);
        $rental = $this->longRental($this->rentalCustomer());
        $this->assertSame('free', $rental->cancellation_policy);

        // Réactivées ensuite : la réservation garde l'annulation gratuite promise au client
        Setting::updateOrCreate(['name' => 'RENTAL_CANCELLATION_FEES_ENABLED'], ['value' => '1']);
        Carbon::setTestNow('2026-12-14 10:00:00');
        $this->cancel($rental)->assertOk();

        $this->assertSame(374000, $rental->fresh()->refund_amount);
        $this->assertSame(0, (int) RentalPayout::sum('amount'));
    }

    /** @test */
    public function disabling_fees_does_not_change_existing_bookings()
    {
        $rental = $this->longRental($this->rentalCustomer());
        Setting::updateOrCreate(['name' => 'RENTAL_CANCELLATION_FEES_ENABLED'], ['value' => '0']);
        Carbon::setTestNow('2026-12-14 10:00:00');

        $this->cancel($rental)->assertOk();

        $this->assertSame(374000 - 175000, $rental->fresh()->refund_amount);
    }

    /** @test */
    public function new_bookings_use_the_single_scale()
    {
        $rental = $this->longRental($this->rentalCustomer());
        $this->assertSame('tiered', $rental->cancellation_policy);
        Carbon::setTestNow('2026-12-13 10:00:00');

        $this->cancel($rental)->assertOk();

        $this->assertSame(374000 - 105000, $rental->fresh()->refund_amount);
    }

    /** @test */
    public function missing_refunds_are_created_per_period()
    {
        $rental = $this->longRental($this->rentalCustomer());
        $this->confirm($this->payPeriod($rental, 2));
        // Annulée depuis le dashboard : il n'écrit que les montants
        $rental->periods()->get()->each(fn (RentalPeriod $p) => $p->update(['refund_amount' => (int) $p->amount * ($p->payment_id ? 1 : 0)]));
        $rental->update(['status' => Rental::CANCELLED, 'cancelled_by' => 'admin', 'cancelled_at' => now(), 'refund_amount' => 724000]);

        $this->artisan('rentals:process')->assertSuccessful();
        $this->artisan('rentals:process')->assertSuccessful();

        $this->assertSame([374000, 350000], PaymentRefund::orderBy('id')->pluck('amount')->map(fn ($a) => (int) $a)->all());
    }
}
