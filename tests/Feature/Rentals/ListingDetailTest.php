<?php

namespace Tests\Feature\Rentals;

use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

class ListingDetailTest extends TestCase
{
    use CreatesRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->openMarketplace();
        $this->fakeGoogle(12);
    }

    private function detail(RentalListing $listing, array $params = []): TestResponse
    {
        return $this->actingAs($this->rentalCustomer(), 'api-customers')->getJson("/api/v1/rental-listings/{$listing->id}?".http_build_query($params + [
            'start_date' => '2026-12-15', 'end_date' => '2026-12-17', 'shift' => 'day', 'latitude' => 5.36, 'longitude' => -3.98,
        ]));
    }

    /** @test */
    public function the_page_shows_the_vehicle_its_price_and_its_calendar()
    {
        $listing = $this->listing(['description' => 'Camion récent', 'refused_products' => ['ciment']]);
        $this->rental(Rental::CONFIRMED, ['rental_listing_id' => $listing->id, 'start_date' => '2026-12-20', 'end_date' => '2026-12-21']);

        $this->detail($listing)->assertOk()
            ->assertJsonCount(4, 'data.photos')
            ->assertJsonPath('data.description', 'Camion récent')
            ->assertJsonPath('data.revision', $listing->revision)
            ->assertJsonPath('data.refused_products', ['ciment'])
            ->assertJsonPath('data.conditions.fuel', 'customer')
            ->assertJsonPath('data.is_available', true)
            ->assertJsonPath('data.price.rental_amount', 150000)
            ->assertJsonPath('data.price.delivery_amount', 24000)
            ->assertJsonPath('data.price.total_amount', 174000)
            ->assertJsonPath('data.payment_schedule', [['label' => 'À la réservation', 'amount' => 174000]])
            ->assertJsonPath('data.cancellation_policy.code', 'tiered')
            ->assertJsonPath('data.work_day.0', ['shift' => 'day', 'hours' => 8, 'start_from' => '05:00', 'start_to' => '14:00'])
            ->assertJsonPath('data.video', null)
            ->assertJsonPath('data.unavailable_days', ['2026-12-20', '2026-12-21']);

        $this->detail($listing, ['month' => '2027-01'])->assertOk()->assertJsonPath('data.unavailable_days', []);
    }

    /** @test */
    public function private_data_never_appears()
    {
        $listing = $this->listing();
        $body = $this->detail($listing)->assertOk()->getContent();

        $this->assertStringNotContainsString($listing->driver->phone, $body);
        $this->assertStringNotContainsString($listing->engin->numero_carte_grise, $body);
        $this->assertStringNotContainsString('carte-grise.pdf', $body);
        // Part d'Ouego et du chauffeur : ne regarde pas le client
        $this->assertStringNotContainsString('commission', $body);
        $this->assertStringNotContainsString('driver_amount', $body);
    }

    /** @test */
    public function a_vehicle_taken_on_these_dates_is_shown_as_unavailable()
    {
        $listing = $this->listing(['min_days' => 2]);
        $this->rental(Rental::CONFIRMED, ['rental_listing_id' => $listing->id, 'start_date' => '2026-12-17', 'end_date' => '2026-12-18']);

        $this->detail($listing)->assertOk()->assertJsonPath('data.is_available', false);
        $this->detail($listing, ['end_date' => '2026-12-16'])->assertJsonPath('data.is_available', true);
        $this->detail($listing, ['end_date' => '2026-12-15'])->assertJsonPath('data.is_available', false);
        $this->detail($listing, ['end_date' => '2026-12-16', 'latitude' => 7.69])->assertJsonPath('data.is_available', false);
    }

    /** @test */
    public function a_vehicle_without_a_night_price_is_unavailable_at_night()
    {
        $dayOnly = $this->listing(['night_price' => null]);
        $dayAndNight = $this->listing(['night_price' => 30000]);

        $this->detail($dayOnly, ['shift' => 'day'])->assertOk()->assertJsonPath('data.is_available', true);
        foreach (['night', 'double'] as $shift) {
            $this->detail($dayOnly, ['shift' => $shift])->assertOk()->assertJsonPath('data.is_available', false);
            $this->detail($dayAndNight, ['shift' => $shift])->assertOk()->assertJsonPath('data.is_available', true);
        }
    }

    /** @test */
    public function a_hidden_listing_is_not_found()
    {
        $this->detail($this->listing(['status' => RentalListing::SUSPENDED]))->assertNotFound();
    }

    /** @test */
    public function nothing_is_shown_while_the_marketplace_is_closed()
    {
        Setting::updateOrCreate(['name' => 'RENTAL_MARKETPLACE_ENABLED'], ['value' => '0']);

        $this->detail($this->listing())->assertForbidden();
    }
}
