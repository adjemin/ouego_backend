<?php

namespace Tests\Feature\Rentals;

use App\Models\Driver;
use App\Models\RentalListing;
use App\Rentals\CancellationPolicy;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Politiques souple, standard et stricte, et locations de plus de 7 jours. */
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
    public function policy_thresholds()
    {
        $this->assertSame(['flexible', 'standard', 'strict'], CancellationPolicy::ALL);
        $this->assertSame([24, 48, 168], array_map([CancellationPolicy::class, 'freeHours'], CancellationPolicy::ALL));
        $this->assertSame([10, 30, 50], array_map([CancellationPolicy::class, 'keptPercent'], CancellationPolicy::ALL));
    }

    /** @test */
    public function driver_sets_the_cancellation_policy_without_new_review()
    {
        $listing = $this->listing(['driver_id' => $this->driver->id, 'status' => RentalListing::PUBLISHED]);

        $this->update($listing, ['cancellation_policy' => 'strict'])->assertOk()
            ->assertJsonPath('data.cancellation_policy', 'strict');

        $listing->refresh();
        $this->assertSame([RentalListing::PUBLISHED, 'strict', 2], [$listing->status, $listing->cancellation_policy, $listing->revision]);
    }

    /** @test */
    public function unknown_policy_is_rejected()
    {
        $listing = $this->listing(['driver_id' => $this->driver->id]);

        $this->update($listing, ['cancellation_policy' => 'moyenne'])->assertStatus(422);
    }

    /** @test */
    public function min_days_can_exceed_seven()
    {
        $listing = $this->listing(['driver_id' => $this->driver->id]);

        $this->update($listing, ['min_days' => 10, 'max_days' => 60])->assertOk();
        $this->assertSame(10, $listing->fresh()->min_days);
    }

    /** @test */
    public function the_listing_detail_describes_its_policy()
    {
        $this->openMarketplace();
        $this->fakeGoogle();
        $listing = $this->listing(['cancellation_policy' => 'flexible']);

        $this->actingAs($this->rentalCustomer(), 'api-customers')->getJson("/api/v1/rental-listings/{$listing->id}?".http_build_query([
            'start_date' => '2026-12-15', 'end_date' => '2026-12-17', 'shift' => 'day', 'latitude' => 5.36, 'longitude' => -3.98,
        ]))->assertOk()
            ->assertJsonPath('data.cancellation_policy.code', 'flexible')
            ->assertJsonPath('data.cancellation_policy.text', CancellationPolicy::describe('flexible'));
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
