<?php

namespace Tests\Feature\Rentals;

use App\Models\Driver;
use App\Models\Engin;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Rentals\SafetyChecklist;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Checklist de sécurité : déclarée par le chauffeur, montrée au client à titre d'information. */
class SafetyChecklistTest extends TestCase
{
    use CreatesRentals;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->openMarketplace();
        $this->fakeGoogle(12);
        $this->driver = $this->rentalDriver();
    }

    private function checklist(array $changes = []): array
    {
        return $changes + array_fill_keys(array_keys(SafetyChecklist::ITEMS), true);
    }

    private function own(array $attrs = [], ?array $checklist = null): RentalListing
    {
        $listing = $this->listing($attrs + ['driver_id' => $this->driver->id]);
        $listing->engin->update(['safety_checklist' => $checklist]);

        return $listing;
    }

    private function asDriver(string $method, string $path, array $data = []): TestResponse
    {
        return $this->actingAs($this->driver, 'api-drivers')->json($method, "/api/v1/drivers/{$path}", $data);
    }

    private function compliance(?array $items): array
    {
        return array_column($items, 'is_compliant', 'code');
    }

    /** @test */
    public function the_driver_fills_it_when_registering_and_updating_his_vehicle()
    {
        $this->asDriver('POST', 'cars/create', ['safety_checklist' => $this->checklist(['beacon' => false])])->assertOk();
        $car = Engin::where('driver_id', (string) $this->driver->id)->sole();
        $this->assertEquals($this->checklist(['beacon' => false]), $car->safety_checklist);

        // Valeurs d'un formulaire : enregistrées en booléens
        $this->asDriver('PUT', "cars/{$car->id}/update", ['safety_checklist' => $this->checklist(['beacon' => '1', 'tyres' => '0'])])->assertOk();
        $saved = $car->fresh()->safety_checklist;
        $this->assertSame([true, false], [$saved['beacon'], $saved['tyres']]);

        // Une modification sans checklist, comme en envoient les anciennes versions de l'app, ne l'efface pas
        $this->asDriver('PUT', "cars/{$car->id}/update", ['color' => 'rouge'])->assertOk();
        $this->assertSame($saved, $car->fresh()->safety_checklist);
    }

    /** @test */
    public function an_older_app_still_registers_a_vehicle_without_it()
    {
        $this->asDriver('POST', 'cars/create', ['brand' => 'Renault'])->assertOk();

        $this->assertNull(Engin::where('driver_id', (string) $this->driver->id)->sole()->safety_checklist);
    }

    /**
     * @test
     * @dataProvider invalidChecklists
     */
    public function an_incomplete_or_invalid_checklist_is_rejected(mixed $checklist)
    {
        $listing = $this->own([], $this->checklist());
        $message = "Checklist de sécurité incomplète : indiquez pour chaque point s'il est conforme ou non";

        $this->asDriver('POST', 'cars/create', ['safety_checklist' => $checklist])->assertStatus(400)->assertJsonPath('message', $message);
        $this->asDriver('PUT', "cars/{$listing->engin_id}/update", ['safety_checklist' => $checklist])->assertStatus(400)->assertJsonPath('message', $message);
        $this->asDriver('PUT', "rental-listings/{$listing->id}", ['safety_checklist' => $checklist])->assertStatus(422)->assertJsonPath('message', $message);

        $this->assertSame(1, Engin::where('driver_id', (string) $this->driver->id)->count());
        $this->assertEquals($this->checklist(), $listing->engin->fresh()->safety_checklist);
    }

    public static function invalidChecklists(): array
    {
        $full = array_fill_keys(array_keys(SafetyChecklist::ITEMS), true);

        return [
            'vide' => [[]],
            'nulle' => [null],
            'texte' => ['ok'],
            'un point oublié' => [array_diff_key($full, ['tyres' => 1])],
            'un point sans réponse' => [['tyres' => null] + $full],
            'une réponse invalide' => [['tyres' => 'usé'] + $full],
            'un point inconnu' => [$full + ['turbo' => true]],
        ];
    }

    /** @test */
    public function a_published_listing_gets_it_by_an_update_and_stays_online()
    {
        $listing = $this->own();

        // Sans checklist, l'annonce déjà en ligne reste modifiable
        $this->asDriver('PUT', "rental-listings/{$listing->id}", ['description' => 'Révisé'])->assertOk()
            ->assertJsonPath('data.status', 'PUBLISHED')
            ->assertJsonPath('data.safety_checklist', null)
            ->assertJsonPath('data.missing_details', []);

        $response = $this->asDriver('PUT', "rental-listings/{$listing->id}", ['safety_checklist' => $this->checklist(['lights' => false])])
            ->assertOk()->assertJsonPath('data.status', 'PUBLISHED');
        $this->assertEquals($this->checklist(['lights' => false]), $response->json('data.safety_checklist'));
        $this->assertFalse($listing->engin->fresh()->safety_checklist['lights']);
    }

    /** @test */
    public function changing_the_papers_of_a_vehicle_without_it_does_not_send_the_listing_back_to_draft()
    {
        $listing = $this->own();

        $this->asDriver('PUT', "cars/{$listing->engin_id}/update", ['date_mise_en_production' => '2021'])->assertOk();

        $this->assertSame(RentalListing::PENDING_REVIEW, $listing->fresh()->status);
    }

    /** @test */
    public function a_new_listing_needs_it_but_a_non_compliant_point_does_not_block()
    {
        $listing = $this->own(['status' => RentalListing::DRAFT]);

        $this->asDriver('PUT', "rental-listings/{$listing->id}/submit")->assertStatus(422)
            ->assertJsonPath('data.missing', ['safety_checklist'])
            ->assertJsonPath('data.missing_details.0.target', 'listing');

        $this->asDriver('PUT', "rental-listings/{$listing->id}", ['safety_checklist' => $this->checklist(['fire_extinguisher' => false])])->assertOk();
        $this->asDriver('PUT', "rental-listings/{$listing->id}/submit")->assertOk()->assertJsonPath('data.status', 'PENDING_REVIEW');
    }

    /** @test */
    public function it_can_be_sent_when_creating_the_listing()
    {
        $car = Engin::create(['driver_id' => $this->driver->id]);

        $this->asDriver('POST', 'rental-listings', ['engin_id' => $car->id, 'safety_checklist' => $this->checklist()])->assertOk();

        $this->assertEquals($this->checklist(), $car->fresh()->safety_checklist);
    }

    /** @test */
    public function the_customer_sees_it_on_the_vehicle_page()
    {
        $page = fn (RentalListing $listing) => $this->actingAs($this->rentalCustomer(), 'api-customers')
            ->getJson("/api/v1/rental-listings/{$listing->id}?start_date=2026-12-15&end_date=2026-12-17&shift=day&latitude=5.36&longitude=-3.98")->assertOk();

        $items = $page($this->own([], $this->checklist(['tyres' => false])))->json('data.safety_checklist');
        $this->assertSame(array_keys(SafetyChecklist::ITEMS), array_column($items, 'code'));
        $this->assertSame(['code' => 'lights', 'label' => 'Phares, feux et clignotants en état de marche', 'is_compliant' => true], $items[0]);
        $this->assertSame(['tyres'], array_keys($this->compliance($items), false, true));

        $page($this->own())->assertJsonPath('data.safety_checklist', null);
    }

    /** @test */
    public function the_rental_keeps_the_checklist_declared_at_the_delivery()
    {
        $listing = $this->own([], $this->checklist());
        $rental = $this->paidRental(Rental::CONFIRMED, ['rental_listing_id' => $listing->id]);
        $seen = fn () => $this->compliance($this->actingAs($rental->customer, 'api-customers')
            ->getJson("/api/v1/rentals/{$rental->id}")->assertOk()->json('data.safety_checklist'));

        // Avant la livraison : la dernière version du chauffeur
        $listing->engin->update(['safety_checklist' => $this->checklist(['beacon' => false])]);
        $this->assertFalse($seen()['beacon']);

        Carbon::setTestNow('2027-01-10 06:00:00');
        $this->asDriver('PUT', "rentals/{$rental->id}/deliver", [
            'photos' => array_map(fn ($i) => "https://files.ouego.test/{$i}.jpg", range(1, 4)),
        ])->assertOk();

        // Après : figée, même si le chauffeur la corrige
        $listing->engin->update(['safety_checklist' => $this->checklist(['tyres' => false])]);
        $this->assertSame([false, true], [$seen()['beacon'], $seen()['tyres']]);
    }

    /** @test */
    public function a_rental_delivered_without_checklist_shows_none_even_if_it_is_filled_later()
    {
        $listing = $this->own([], $this->checklist());
        $rental = $this->paidRental(Rental::ONGOING, ['rental_listing_id' => $listing->id, 'delivered_at' => now()]);

        $this->actingAs($rental->customer, 'api-customers')->getJson("/api/v1/rentals/{$rental->id}")
            ->assertOk()->assertJsonPath('data.safety_checklist', null);
    }
}
