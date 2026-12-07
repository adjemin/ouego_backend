<?php

namespace Tests\Feature\Rentals;

use App\Models\Driver;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\RentalUnavailability;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

class UnavailabilityTest extends TestCase
{
    use CreatesRentals;

    private RentalListing $listing;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->listing = $this->listing();
    }

    private function block(string $start, string $end, ?Driver $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->listing->driver, 'api-drivers')->postJson(
            "/api/v1/drivers/rental-listings/{$this->listing->id}/unavailabilities",
            ['start_date' => $start, 'end_date' => $end, 'reason' => 'Entretien'],
        );
    }

    /** @test */
    public function a_driver_blocks_lists_and_frees_days()
    {
        $url = "/api/v1/drivers/rental-listings/{$this->listing->id}/unavailabilities";
        $id = $this->block('2026-12-15', '2026-12-16')->assertOk()->assertJsonPath('data.start_date', '2026-12-15')->json('data.id');

        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.end_date', '2026-12-16');
        $this->deleteJson("{$url}/{$id}")->assertOk();
        $this->assertSame(0, RentalUnavailability::count());
        // Le statut de l'annonce ne dépend pas de son calendrier
        $this->assertSame(RentalListing::PUBLISHED, $this->listing->fresh()->status);
    }

    /** @test */
    public function booked_days_cannot_be_blocked()
    {
        $this->rental(Rental::PAYMENT_PENDING, [
            'rental_listing_id' => $this->listing->id, 'start_date' => '2026-12-15', 'end_date' => '2026-12-17', 'blocked_until' => '2026-12-19',
        ]);

        $this->block('2026-12-17', '2026-12-20')->assertStatus(400)
            ->assertJsonPath('message', "Ces jours sont déjà réservés : annulez d'abord la réservation");
        // La remise en état peut être prolongée
        $this->block('2026-12-18', '2026-12-22')->assertOk();
    }

    /** @test */
    public function past_or_reversed_dates_are_rejected()
    {
        $this->block('2026-12-08', '2026-12-10')->assertStatus(422);
        $this->block('2026-12-12', '2026-12-11')->assertStatus(422);
        $this->block('demain', '2026-12-11')->assertStatus(422);
    }

    /** @test */
    public function another_driver_cannot_touch_the_calendar()
    {
        $id = $this->block('2026-12-15', '2026-12-16')->json('data.id');
        $other = $this->rentalDriver();
        $theirs = $this->listing(['driver_id' => $other->id]);

        $this->block('2026-12-20', '2026-12-21', $other)->assertNotFound();
        $this->actingAs($other, 'api-drivers');
        $this->deleteJson("/api/v1/drivers/rental-listings/{$this->listing->id}/unavailabilities/{$id}")->assertNotFound();
        $this->deleteJson("/api/v1/drivers/rental-listings/{$theirs->id}/unavailabilities/{$id}")->assertNotFound();
        $this->assertSame(1, RentalUnavailability::count());
    }
}
