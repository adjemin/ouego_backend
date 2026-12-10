<?php

namespace Tests\Support;

use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentalPeriod;
use App\Payments\Data\GatewayPaymentStatus;
use App\Payments\PaymentService;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Location de 17 jours du 15 au 31 décembre 2026 à 50 000 par jour, chantier à 12 km : périodes de 374 000, 350 000
 * et 150 000, versements de 369 000, 350 000 et 150 000. À utiliser avec CreatesRentals.
 */
trait DrivesLongRentals
{
    /** Réservée par l'API le 9 décembre, période 1 payée et acceptée. */
    protected function longRental(array $listing = [], string $shift = 'day'): Rental
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->openMarketplace();
        $this->fakeGoogle();
        $listing = $this->listing($listing + ['max_days' => null]);
        $expected = 17 * ($shift === 'day' ? $listing->day_price : ($listing->night_price ?? $listing->day_price)) + 24000;
        $id = $this->book($listing, $this->rentalCustomer(), ['end_date' => '2026-12-31', 'shift' => $shift, 'expected_total' => $expected])
            ->assertOk()->json('data.id');
        $rental = Rental::findOrFail($id);
        $this->confirmPayment($this->payPeriod($rental, 1));
        $this->actingAs($rental->driver, 'api-drivers')->putJson("/api/v1/drivers/rentals/{$rental->id}/accept")->assertOk();

        return $rental->fresh();
    }

    /** Livrée le 15 décembre à 8h. */
    protected function deliveredLongRental(array $listing = [], string $shift = 'day'): Rental
    {
        $rental = $this->longRental($listing, $shift);
        Carbon::setTestNow('2026-12-15 08:00:00');
        $this->actingAs($rental->driver, 'api-drivers')->putJson("/api/v1/drivers/rentals/{$rental->id}/deliver", [
            'photos' => array_map(fn ($n) => "https://files.ouego.test/{$n}.jpg", ['a', 'b', 'c', 'd']),
        ])->assertOk();

        return $rental->fresh();
    }

    protected function payPeriod(Rental $rental, int $sequence): int
    {
        return $this->payPeriodResponse($rental, $sequence)->assertOk()->json('data.id');
    }

    protected function payPeriodResponse(Rental $rental, int $sequence): TestResponse
    {
        return $this->actingAs($rental->customer, 'api-customers')
            ->putJson("/api/v1/rentals/{$rental->id}/periods/{$sequence}/pay", ['payment_method' => 'wave']);
    }

    protected function confirmPayment(int $paymentId): void
    {
        $payment = Payment::findOrFail($paymentId);
        app(PaymentService::class)->applyStatus($payment, new GatewayPaymentStatus(
            GatewayPaymentStatus::SUCCESSFUL, (int) $payment->amount, '+2250700000001', 'wave',
        ));
    }

    protected function returnVehicle(Rental $rental): TestResponse
    {
        return $this->actingAs($rental->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/rentals/{$rental->id}/return", ['photos' => ['https://files.ouego.test/e.jpg']]);
    }

    protected function processAt(string $at): void
    {
        Carbon::setTestNow($at);
        $this->artisan('rentals:process')->assertSuccessful();
    }

    protected function period(Rental $rental, int $sequence): RentalPeriod
    {
        return $rental->periods()->where('sequence', $sequence)->sole();
    }
}
