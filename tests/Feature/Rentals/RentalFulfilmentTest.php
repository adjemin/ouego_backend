<?php

namespace Tests\Feature\Rentals;

use App\Models\CustomerNotification;
use App\Models\Rental;
use App\Models\RentalPayout;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Location du 10 au 12 janvier 2027. */
class RentalFulfilmentTest extends TestCase
{
    use CreatesRentals;

    private function byDriver(Rental $rental, string $action, int $photos = 0): TestResponse
    {
        return $this->actingAs($rental->driver, 'api-drivers')->putJson("/api/v1/drivers/rentals/{$rental->id}/{$action}", [
            'photos' => array_map(fn ($i) => "https://files.ouego.test/{$action}-{$i}.jpg", $photos ? range(1, $photos) : []),
        ]);
    }

    private function confirmReception(Rental $rental): TestResponse
    {
        return $this->actingAs($rental->customer, 'api-customers')->putJson("/api/v1/rentals/{$rental->id}/confirm-reception");
    }

    /** @test */
    public function the_driver_delivers_with_at_least_one_photo_from_the_first_day()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);

        Carbon::setTestNow('2027-01-09 23:59:00');
        $this->byDriver($rental, 'deliver', 4)->assertStatus(400);

        Carbon::setTestNow('2027-01-10 06:00:00');
        $this->byDriver($rental, 'deliver', 0)->assertStatus(422);
        $this->byDriver($rental, 'deliver', 1)->assertOk()->assertJsonPath('data.status', 'ONGOING')->assertJsonCount(1, 'data.photos');

        $this->assertSame('2027-01-10 06:00:00', $rental->fresh()->delivered_at->toDateTimeString());
        $this->assertSame(1, CustomerNotification::where(['customer_id' => $rental->customer_id, 'type' => 'rentals'])->count());
        $this->byDriver($rental, 'deliver', 4)->assertStatus(400);
        $this->assertSame(1, $rental->photos()->count());
    }

    /** @test */
    public function a_delivery_can_be_declared_until_24_hours_after_the_end()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);

        Carbon::setTestNow('2027-01-14 00:00:00');
        $this->byDriver($rental, 'deliver', 4)->assertStatus(400);
        $this->assertSame(Rental::CONFIRMED, $rental->fresh()->status);

        Carbon::setTestNow('2027-01-13 23:59:00');
        $this->byDriver($rental, 'deliver', 4)->assertOk();
    }

    /** @test */
    public function the_customer_confirms_the_reception_once()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);
        $this->confirmReception($rental)->assertStatus(400);

        $rental->update(['status' => Rental::ONGOING]);
        $this->actingAs($this->rentalCustomer(), 'api-customers')->putJson("/api/v1/rentals/{$rental->id}/confirm-reception")->assertNotFound();

        Carbon::setTestNow('2027-01-10 08:00:00');
        $this->confirmReception($rental)->assertOk();
        Carbon::setTestNow('2027-01-10 09:00:00');
        $this->confirmReception($rental)->assertOk();
        $this->assertSame('2027-01-10 08:00:00', $rental->fresh()->received_at->toDateTimeString());
    }

    /** @test */
    public function the_driver_returns_with_photos_from_the_last_day()
    {
        $rental = $this->paidRental(Rental::ONGOING);

        Carbon::setTestNow('2027-01-11 18:00:00');
        $this->byDriver($rental, 'return', 2)->assertStatus(400);

        Carbon::setTestNow('2027-01-12 18:00:00');
        $this->byDriver($rental, 'return')->assertStatus(422);
        $this->byDriver($rental, 'return', 1)->assertOk()->assertJsonPath('data.status', 'FINISHED');
        $this->byDriver($rental, 'return', 1)->assertStatus(400);

        $payout = RentalPayout::sole();
        $this->assertSame([169000, $rental->driver_id, RentalPayout::PENDING], [$payout->amount, $payout->driver_id, $payout->status]);
    }

    /**
     * @test
     * @dataProvider deadlines
     */
    public function the_payout_is_due_24_hours_after_the_latest_of_end_and_return(string $shift, string $returnedAt, string $dueAt)
    {
        $rental = $this->paidRental(Rental::ONGOING, ['shift' => $shift]);
        Carbon::setTestNow($returnedAt);

        $this->byDriver($rental, 'return', 1)->assertOk();

        $this->assertSame($dueAt, RentalPayout::sole()->due_at->toDateTimeString());
    }

    public static function deadlines(): array
    {
        return [
            'jour, rendu le dernier soir' => ['day', '2027-01-12 18:00:00', '2027-01-14 00:00:00'],
            'nuit, rendu avant 7 h' => ['night', '2027-01-13 06:00:00', '2027-01-14 07:00:00'],
            'jour, rendu le lendemain' => ['day', '2027-01-13 10:00:00', '2027-01-14 10:00:00'],
        ];
    }

    /** @test */
    public function ready_shortens_the_turnaround()
    {
        $rental = $this->paidRental(Rental::ONGOING, ['blocked_until' => '2027-01-15']);
        $this->byDriver($rental, 'ready')->assertStatus(400);

        $rental->update(['status' => Rental::FINISHED]);
        Carbon::setTestNow('2027-01-14 09:00:00');
        $this->byDriver($rental, 'ready')->assertOk()->assertJsonPath('data.blocked_until', '2027-01-13');

        // Jamais allongée par un second appel
        Carbon::setTestNow('2027-01-20 09:00:00');
        $this->byDriver($rental, 'ready')->assertOk()->assertJsonPath('data.blocked_until', '2027-01-13');
    }

    /** @test */
    public function ready_never_frees_the_rented_days()
    {
        $rental = $this->paidRental(Rental::FINISHED, ['blocked_until' => '2027-01-15']);

        Carbon::setTestNow('2027-01-12 20:00:00');
        $this->byDriver($rental, 'ready')->assertOk()->assertJsonPath('data.blocked_until', '2027-01-12');
    }

    /** @test */
    public function another_driver_cannot_act()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);
        $this->actingAs($this->rentalDriver(), 'api-drivers');

        foreach (['deliver', 'return', 'ready'] as $action) {
            $this->putJson("/api/v1/drivers/rentals/{$rental->id}/{$action}", ['photos' => array_fill(0, 4, 'https://a.test/1.jpg')])->assertNotFound();
        }
    }
}
