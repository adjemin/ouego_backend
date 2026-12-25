<?php

namespace Tests\Feature\Drivers;

use App\Models\Driver;
use App\Models\Engin;
use App\Models\TypeEnginModel;
use Tests\TestCase;

class DriverCarTest extends TestCase
{
    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driver = Driver::factory()->create();
        TypeEnginModel::create(['type_engin_slug' => 'camion-benne', 'title' => '6 roues (8m3)', 'slug' => '6-roues-8m3']);
        TypeEnginModel::create(['type_engin_slug' => 'camion-plateau-standard', 'title' => '4 roues', 'slug' => '4-roues']);
    }

    /** @test */
    public function a_car_can_be_created_with_its_model_and_gets_the_model_type()
    {
        $this->actingAs($this->driver, 'api-drivers')
            ->postJson('/api/v1/drivers/cars/create', ['type_engin_model_slug' => '6-roues-8m3'])
            ->assertOk();

        $car = Engin::where('driver_id', (string) $this->driver->id)->sole();
        $this->assertSame('6-roues-8m3', $car->type_engin_model_slug);
        $this->assertSame('camion-benne', $car->type_engin);
    }

    /** @test */
    public function a_car_can_still_be_created_without_model()
    {
        $this->actingAs($this->driver, 'api-drivers')
            ->postJson('/api/v1/drivers/cars/create', ['car_docs' => ['carte-grise.pdf']])
            ->assertOk();

        $car = Engin::where('driver_id', (string) $this->driver->id)->sole();
        $this->assertNull($car->type_engin_model_slug);
        $this->assertNull($car->type_engin);
    }

    /** @test */
    public function an_unknown_model_is_rejected_at_creation()
    {
        $this->actingAs($this->driver, 'api-drivers')
            ->postJson('/api/v1/drivers/cars/create', ['type_engin_model_slug' => 'inconnu'])
            ->assertStatus(400);

        $this->assertSame(0, Engin::count());
    }

    /** @test */
    public function the_driver_can_set_the_model_of_his_car()
    {
        $car = Engin::create(['driver_id' => $this->driver->id, 'type_engin' => 'camion-benne']);

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/cars/{$car->id}/update", ['type_engin_model_slug' => '4-roues', 'color' => 'rouge'])
            ->assertOk();

        $car->refresh();
        $this->assertSame('4-roues', $car->type_engin_model_slug);
        $this->assertSame('camion-plateau-standard', $car->type_engin);
        $this->assertSame('rouge', $car->color);
    }

    /** @test */
    public function an_unknown_model_is_rejected_at_update()
    {
        $car = Engin::create(['driver_id' => $this->driver->id, 'type_engin_model_slug' => '6-roues-8m3', 'type_engin' => 'camion-benne']);

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/cars/{$car->id}/update", ['type_engin_model_slug' => 'inconnu'])
            ->assertStatus(400);

        $this->assertSame('6-roues-8m3', $car->fresh()->type_engin_model_slug);
    }

    /** @test */
    public function a_driver_cannot_update_the_car_of_another_driver()
    {
        $other = Driver::factory()->create();
        $car = Engin::create(['driver_id' => $other->id, 'color' => 'bleu']);

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/cars/{$car->id}/update", ['color' => 'rouge'])
            ->assertNotFound();

        $this->assertSame('bleu', $car->fresh()->color);
    }

    /** @test */
    public function the_owner_of_a_car_cannot_be_changed()
    {
        $other = Driver::factory()->create();
        $car = Engin::create(['driver_id' => $this->driver->id]);

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/cars/{$car->id}/update", ['driver_id' => $other->id])
            ->assertOk();

        $this->assertSame((string) $this->driver->id, (string) $car->fresh()->driver_id);
    }

    /** @test */
    public function a_car_is_created_with_its_registration_details()
    {
        $this->actingAs($this->driver, 'api-drivers')->postJson('/api/v1/drivers/cars/create', [
            'immatriculation' => '1234AB01', 'numero_carte_grise' => 'CG-1', 'brand' => 'Renault', 'date_mise_en_production' => '2020',
        ])->assertOk();

        $car = Engin::where('driver_id', (string) $this->driver->id)->sole();
        $this->assertSame(['1234AB01', 'CG-1', 'Renault'], [$car->immatriculation, $car->numero_carte_grise, $car->brand]);
        $this->assertSame('2020-01-01', $car->date_mise_en_production->toDateString());
    }

    /** @test */
    public function a_registration_number_is_used_once()
    {
        Engin::create(['driver_id' => Driver::factory()->create()->id, 'immatriculation' => '1234AB01']);
        $car = Engin::create(['driver_id' => $this->driver->id, 'immatriculation' => '5678CD01']);
        $message = 'Cette immatriculation est déjà enregistrée';

        $this->actingAs($this->driver, 'api-drivers')->postJson('/api/v1/drivers/cars/create', ['immatriculation' => '1234AB01'])
            ->assertStatus(400)->assertJsonPath('message', $message);
        $this->actingAs($this->driver, 'api-drivers')->putJson("/api/v1/drivers/cars/{$car->id}/update", ['immatriculation' => '1234AB01'])
            ->assertStatus(400)->assertJsonPath('message', $message);
        // Renvoyer sa propre immatriculation reste possible
        $this->actingAs($this->driver, 'api-drivers')->putJson("/api/v1/drivers/cars/{$car->id}/update", ['immatriculation' => '5678CD01'])
            ->assertOk();
    }

    /** @test */
    public function an_invalid_production_date_is_rejected()
    {
        $car = Engin::create(['driver_id' => $this->driver->id]);

        $this->actingAs($this->driver, 'api-drivers')->postJson('/api/v1/drivers/cars/create', ['date_mise_en_production' => 'récent'])
            ->assertStatus(400);
        $this->actingAs($this->driver, 'api-drivers')->putJson("/api/v1/drivers/cars/{$car->id}/update", ['date_mise_en_production' => 'récent'])
            ->assertStatus(400);
    }

    /** @test */
    public function the_driver_can_fill_in_the_whole_registration_card()
    {
        $car = Engin::create(['driver_id' => $this->driver->id]);

        $this->actingAs($this->driver, 'api-drivers')->putJson("/api/v1/drivers/cars/{$car->id}/update", [
            'immatriculation' => 'AA123BB', 'numero_carte_grise' => '123456', 'brand' => 'SINOTRUCK', 'serie' => 'SERIE1',
            'carrosserie' => 'Plateau', 'color' => 'Blanc', 'nombre_essieux' => '4', 'nombre_roues' => '8', 'oil' => 'Gasoil',
            'usages' => 'Public', 'ability_tonne' => '26', 'ptac_tonne' => '36000', 'poids_vide' => '18', 'charge_utile' => '26',
            'puissance_fiscale' => '26', 'date_mise_en_production' => '2026-01-01', 'date_edition' => '2026-01-02',
            'nom_proprietaire' => 'Ouego', 'cylindree' => 9726,
        ])->assertOk();

        $this->assertDatabaseHas('engins', ['id' => $car->id, 'cylindre' => '9726', 'nom_proprietaire' => 'Ouego']);
        $json = $car->fresh()->toArray();
        $this->assertSame(['9726', '9726', 'Public'], [$json['cylindree'], $json['cylindre'], $json['usages']]);
    }

    /** @test */
    public function several_usages_can_be_sent()
    {
        $car = Engin::create(['driver_id' => $this->driver->id]);

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/cars/{$car->id}/update", ['usages' => ['Public', 'Privé']])->assertOk();

        $this->assertSame(['Public', 'Privé'], $car->fresh()->usages);
    }

    /** @test */
    public function dates_can_be_sent_in_french_format()
    {
        $car = Engin::create(['driver_id' => $this->driver->id]);

        $this->actingAs($this->driver, 'api-drivers')->putJson("/api/v1/drivers/cars/{$car->id}/update", [
            'date_mise_en_production' => '05/01/2020', 'date_edition' => '29/09/2021',
        ])->assertOk();
        $car->refresh();
        $this->assertSame('2020-01-05', $car->date_mise_en_production->toDateString());
        $this->assertSame('2021-09-29', $car->date_edition->toDateString());

        // Une année seule, puis une date vidée
        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/cars/{$car->id}/update", ['date_edition' => '2021'])->assertOk();
        $this->assertSame('2021-01-01', $car->fresh()->date_edition->toDateString());
        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/cars/{$car->id}/update", ['date_edition' => ''])->assertOk();
        $this->assertNull($car->fresh()->date_edition);
    }

    public static function invalidDetails(): array
    {
        return [
            'mois et année' => ['date_edition', '09/2021', "Date d'édition invalide"],
            'jour inexistant' => ['date_edition', '31/02/2021', "Date d'édition invalide"],
            'texte' => ['date_edition', 'récent', "Date d'édition invalide"],
            'date future' => ['date_edition', '2999-01-01', "Date d'édition invalide"],
            'liste comme date' => ['date_edition', ['2021-01-01'], "Date d'édition invalide"],
            'liste comme mise en circulation' => ['date_mise_en_production', ['2021'], 'Date de mise en circulation invalide'],
            'liste comme immatriculation' => ['immatriculation', ['AA123BB'], 'Immatriculation : valeur invalide'],
            'liste comme texte' => ['color', ['Blanc'], 'Couleur : valeur invalide'],
            'texte trop long' => ['nom_proprietaire', str_repeat('é', 256), 'Nom du propriétaire : 255 caractères au maximum'],
        ];
    }

    /**
     * @test
     * @dataProvider invalidDetails
     */
    public function an_invalid_detail_is_explained(string $field, mixed $value, string $message)
    {
        $car = Engin::create(['driver_id' => $this->driver->id, 'color' => 'bleu']);

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/cars/{$car->id}/update", [$field => $value])
            ->assertStatus(400)->assertJsonPath('message', $message);
        $this->assertSame('bleu', $car->fresh()->color);
    }
}
