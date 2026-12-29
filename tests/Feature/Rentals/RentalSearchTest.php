<?php

namespace Tests\Feature\Rentals;

use App\Models\Customer;
use App\Models\Engin;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\Setting;
use App\Models\TypeEnginModel;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

class RentalSearchTest extends TestCase
{
    use CreatesRentals;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->openMarketplace();
        $this->customer = $this->rentalCustomer();
    }

    private function search(array $params = []): TestResponse
    {
        return $this->actingAs($this->customer, 'api-customers')->getJson('/api/v1/rental-listings/search?'.http_build_query($params + [
            'type_engin' => 'camion-benne',
            'start_date' => '2026-12-15',
            'end_date' => '2026-12-17',
            'shift' => 'day',
            'latitude' => 5.36,
            'longitude' => -3.98,
        ]));
    }

    private function ids(array $params = []): array
    {
        return array_column($this->search($params)->assertOk()->json('data.items'), 'id');
    }

    /** @test */
    public function only_visible_and_free_listings_are_returned()
    {
        $this->fakeGoogle();
        // Un chauffeur hors ligne reste réservable
        $visible = $this->listing(['driver_id' => $this->rentalDriver(['is_available' => false])->id]);
        foreach ([RentalListing::DRAFT, RentalListing::PENDING_REVIEW, RentalListing::REJECTED, RentalListing::SUSPENDED] as $status) {
            $this->listing(['status' => $status]);
        }
        $this->listing(['driver_id' => $this->rentalDriver(['is_active' => false])->id]);
        $blocked = $this->listing();
        $blocked->driver->forceFill(['is_blocked' => true])->save();
        $this->listing()->driver->delete();
        $this->listing()->engin->delete();
        $this->listing(['min_days' => 4]);
        $this->listing(['max_days' => 2]);
        $this->rental(Rental::REQUESTED, ['start_date' => '2026-12-17', 'end_date' => '2026-12-18']);

        $this->assertSame([$visible->id], $this->ids());
    }

    /** @test */
    public function the_max_distance_is_measured_in_a_straight_line()
    {
        $this->fakeGoogle(80);
        $listing = $this->listing(['max_distance_km' => 50]);

        // Un degré de latitude ≈ 110,6 km ici
        $this->assertSame([$listing->id], $this->ids(['latitude' => 5.30 + 49 / 110.6, 'longitude' => -4.00]));
        $this->assertSame([], $this->ids(['latitude' => 5.30 + 51 / 110.6, 'longitude' => -4.00]));
    }

    /** @test */
    public function a_listing_without_a_max_distance_is_offered_everywhere()
    {
        $this->fakeGoogle(500, 'Korhogo');
        $anywhere = $this->listing(['max_distance_km' => null]);
        $this->listing(['max_distance_km' => 50]);

        $this->assertSame([$anywhere->id], $this->ids(['latitude' => 9.46, 'longitude' => -5.63]));
    }

    /** @test */
    public function filters_narrow_the_results()
    {
        $this->fakeGoogle();
        $cheap = $this->listing(['day_price' => 40000, 'night_price' => 90000]);
        $new = $this->listing(['condition' => 'new', 'is_new_verified' => true, 'day_price' => 80000]);
        Engin::whereKey($new->engin_id)->update(['date_mise_en_production' => '2025-06-01']);
        $unverified = $this->listing(['condition' => 'new', 'is_new_verified' => false, 'day_price' => 70000]);
        TypeEnginModel::create(['type_engin_slug' => 'camion-benne', 'title' => '10 roues', 'slug' => '10-roues', 'transport_km_price' => 1500]);
        Engin::whereKey($unverified->engin_id)->update(['type_engin_model_slug' => '10-roues']);
        $flatbed = $this->listing();
        Engin::whereKey($flatbed->engin_id)->update(['type_engin' => 'camion-plateau-standard']);

        $this->assertEqualsCanonicalizing([$cheap->id, $new->id, $unverified->id], $this->ids());
        $this->assertSame([$flatbed->id], $this->ids(['type_engin' => 'camion-plateau-standard']));
        $this->assertSame([$cheap->id], $this->ids(['max_day_price' => 40000]));
        $this->assertSame([$new->id], $this->ids(['new_only' => 'true']));
        $this->assertSame([$new->id], $this->ids(['min_year' => 2025]));
        $this->assertSame([$unverified->id], $this->ids(['model' => '10-roues']));
    }

    /** @test */
    public function a_listing_without_a_night_price_is_only_offered_for_the_day()
    {
        $this->fakeGoogle();
        $dayOnly = $this->listing(['night_price' => null]);
        $dayAndNight = $this->listing(['night_price' => 30000]);

        $this->assertEqualsCanonicalizing([$dayOnly->id, $dayAndNight->id], $this->ids(['shift' => 'day']));
        $this->assertSame([$dayAndNight->id], $this->ids(['shift' => 'night']));
        $this->assertSame([$dayAndNight->id], $this->ids(['shift' => 'double']));
    }

    /** @test */
    public function the_price_filter_and_sort_use_the_price_of_the_chosen_shift()
    {
        $this->fakeGoogle();
        // Jour : a < b < c. Nuit : c < b < a. Jour et nuit : b (90 000) < c (95 000) < a (120 000)
        $a = $this->listing(['day_price' => 40000, 'night_price' => 80000]);
        $b = $this->listing(['day_price' => 50000, 'night_price' => 40000]);
        $c = $this->listing(['day_price' => 70000, 'night_price' => 25000]);

        $this->assertSame([$a->id, $b->id, $c->id], $this->ids(['sort' => 'price', 'shift' => 'day']));
        $this->assertSame([$c->id, $b->id, $a->id], $this->ids(['sort' => 'price', 'shift' => 'night']));
        $this->assertSame([$b->id, $c->id, $a->id], $this->ids(['sort' => 'price', 'shift' => 'double']));

        // Le maximum est compris
        $this->assertSame([$a->id, $b->id], $this->ids(['sort' => 'price', 'shift' => 'day', 'max_day_price' => 50000]));
        $this->assertSame([$c->id, $b->id], $this->ids(['sort' => 'price', 'shift' => 'night', 'max_day_price' => 40000]));
        $this->assertSame([$b->id], $this->ids(['sort' => 'price', 'shift' => 'double', 'max_day_price' => 90000]));
    }

    /** @test */
    public function results_can_be_sorted_and_demoted_listings_come_last_by_default()
    {
        $this->fakeGoogle();
        $demoted = $this->listing(['departure_latitude' => 5.36, 'departure_longitude' => -3.98, 'day_price' => 10000, 'demoted_until' => now()->addDay()]);
        Engin::whereKey($demoted->engin_id)->update(['date_mise_en_production' => '2026-01-01']);
        $near = $this->listing(['departure_latitude' => 5.35, 'departure_longitude' => -3.98, 'day_price' => 60000, 'demoted_until' => now()->subDay()]);
        $far = $this->listing(['day_price' => 50000]);
        Engin::whereKey($far->engin_id)->update(['date_mise_en_production' => '2022-01-01']);

        $this->assertSame([$near->id, $far->id, $demoted->id], $this->ids());
        $this->assertSame([$demoted->id, $far->id, $near->id], $this->ids(['sort' => 'price']));
        $this->assertSame([$demoted->id, $far->id, $near->id], $this->ids(['sort' => 'year']));
    }

    /** @test */
    public function results_are_paginated_by_20_with_one_google_call()
    {
        $this->fakeGoogle();
        for ($i = 0; $i < 25; $i++) {
            $this->listing(['departure_latitude' => 5.30 + $i / 1000]);
        }

        $first = $this->search()->assertOk()->assertJsonCount(20, 'data.items')->assertJsonPath('data.total', 25)->json('data.items');
        Http::assertSentCount(1);
        $second = $this->search(['page' => 2])->assertOk()->assertJsonCount(5, 'data.items')->json('data.items');
        Http::assertSentCount(2);
        $this->assertCount(25, array_unique(array_column([...$first, ...$second], 'id')));
    }

    /** @test */
    public function the_total_includes_delivery()
    {
        $this->fakeGoogle(12);
        $this->listing();

        $this->search()->assertOk()
            ->assertJsonPath('data.items.0.day_price', 50000)
            ->assertJsonPath('data.items.0.total_amount', 174000)
            ->assertJsonPath('data.items.0.is_payable_online', true)
            ->assertJsonPath('data.items.0.rating', null)
            ->assertJsonPath('data.items.0.year', 2020);
    }

    /** @test */
    public function google_down_returns_results_without_total()
    {
        Http::fake(['*' => Http::response('', 500)]);
        $listing = $this->listing();

        $this->search()->assertOk()->assertJsonPath('data.items.0.id', $listing->id)->assertJsonPath('data.items.0.total_amount', null);
    }

    /**
     * @test
     * @dataProvider cities
     */
    public function driver_expenses_depend_on_the_city_and_the_distance(?string $siteCity, float $km, bool $expected)
    {
        $siteCity === null ? Http::fake(['*' => Http::response('', 500)]) : $this->fakeGoogle($km, $siteCity);
        Setting::updateOrCreate(['name' => 'RENTAL_DRIVER_EXPENSES_PER_DAY'], ['value' => '10000']);
        $this->listing(['max_distance_km' => 500]);

        $this->search(['latitude' => 5.30 + $km / 110.6, 'longitude' => -4.00])->assertOk()
            ->assertJsonPath('data.items.0.is_out_of_city', $expected)
            ->assertJsonPath('data.items.0.driver_expenses_per_day', $expected ? 10000 : null);
    }

    public static function cities(): array
    {
        return [
            'Bingerville à 15 km' => ['Bingerville', 15, false],
            'Yamoussoukro à 200 km' => ['Yamoussoukro', 200, true],
            'même ville à 40 km' => ['Abidjan', 40, false],
            'ville inconnue à 40 km' => [null, 40, true],
            'ville inconnue à 15 km' => [null, 15, false],
        ];
    }

    /** @test */
    public function the_city_is_not_asked_for_a_nearby_site()
    {
        $this->fakeGoogle();
        $this->listing();
        $this->search()->assertOk();

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'geocode'));
    }

    /** @test */
    public function a_total_above_the_operator_limit_is_flagged()
    {
        $this->fakeGoogle();
        $this->listing(['day_price' => 700000]);

        $this->search()->assertOk()->assertJsonPath('data.items.0.is_payable_online', false);
    }

    /** @test */
    public function invalid_searches_are_rejected()
    {
        $this->search(['start_date' => '2026-12-08', 'end_date' => '2026-12-09'])->assertStatus(422);
        $this->search(['end_date' => '2026-12-14'])->assertStatus(422);
        $this->search(['shift' => 'matin'])->assertStatus(422);
        $this->search(['sort' => 'note'])->assertStatus(422);
        $this->search(['end_date' => '2026-12-21'])->assertOk();
    }

    /** @test */
    public function nothing_is_shown_while_the_marketplace_is_closed()
    {
        Setting::updateOrCreate(['name' => 'RENTAL_MARKETPLACE_ENABLED'], ['value' => '0']);

        $this->search()->assertForbidden()->assertJsonPath('message', "La location de véhicules n'est pas encore ouverte");
    }
}
