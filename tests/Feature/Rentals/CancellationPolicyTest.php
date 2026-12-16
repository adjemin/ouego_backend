<?php

namespace Tests\Feature\Rentals;

use App\Models\Driver;
use App\Models\RentalListing;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Barème d'annulation unique, et locations de plus de 7 jours. */
class CancellationPolicyTest extends TestCase
{
    use CreatesRentals;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->driver = $this->rentalDriver();
    }

    private function update(RentalListing $listing, array $data): TestResponse
    {
        return $this->actingAs($this->driver, 'api-drivers')->putJson("/api/v1/drivers/rental-listings/{$listing->id}", $data);
    }

    /** @test */
    public function the_driver_no_longer_chooses_a_policy()
    {
        $listing = $this->listing(['driver_id' => $this->driver->id, 'status' => RentalListing::PUBLISHED]);

        // Une ancienne version de l'app envoie encore le champ : ignoré, sans erreur
        $this->update($listing, ['cancellation_policy' => 'strict', 'description' => 'Révisé'])->assertOk()
            ->assertJsonPath('data.cancellation_policy', 'tiered')
            ->assertJsonPath('data.status', RentalListing::PUBLISHED);
    }

    /** @test */
    public function min_days_can_exceed_seven()
    {
        $listing = $this->listing(['driver_id' => $this->driver->id]);

        $this->update($listing, ['min_days' => 10, 'max_days' => 60])->assertOk();
        $this->assertSame(10, $listing->fresh()->min_days);
    }

    /**
     * @test
     * @testWith [null, "tiered", "50 % à moins de 24 h"]
     *           ["", "tiered", "50 % à moins de 24 h"]
     *           ["1", "tiered", "50 % à moins de 24 h"]
     *           ["0", "free", "remboursé en totalité"]
     */
    public function the_listing_detail_describes_the_policy(?string $setting, string $code, string $text)
    {
        if ($setting !== null) {
            Setting::updateOrCreate(['name' => 'RENTAL_CANCELLATION_FEES_ENABLED'], ['value' => $setting]);
        }
        $this->openMarketplace();
        $this->fakeGoogle();
        $listing = $this->listing();

        $response = $this->actingAs($this->rentalCustomer(), 'api-customers')->getJson("/api/v1/rental-listings/{$listing->id}?".http_build_query([
            'start_date' => '2026-12-15', 'end_date' => '2026-12-17', 'shift' => 'day', 'latitude' => 5.36, 'longitude' => -3.98,
        ]))->assertOk()
            ->assertJsonPath('data.cancellation_policy.code', $code);
        $this->assertStringContainsString($text, $response->json('data.cancellation_policy.text'));
    }

    /** @test */
    public function search_accepts_twenty_days()
    {
        $this->openMarketplace();
        $this->fakeGoogle();
        $this->listing(['max_days' => null]);

        $this->actingAs($this->rentalCustomer(), 'api-customers')->getJson('/api/v1/rental-listings/search?'.http_build_query([
            'type_engin' => 'camion-benne', 'start_date' => '2026-12-15', 'end_date' => '2027-01-03', 'shift' => 'day',
            'latitude' => 5.36, 'longitude' => -3.98,
        ]))->assertOk()->assertJsonCount(1, 'data.items');
    }
}
