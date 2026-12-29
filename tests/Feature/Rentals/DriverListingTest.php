<?php

namespace Tests\Feature\Rentals;

use App\Models\Driver;
use App\Models\Engin;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\TypeEnginModel;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

class DriverListingTest extends TestCase
{
    use CreatesRentals;

    private const URL = '/api/v1/drivers/rental-listings';

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driver = $this->rentalDriver();
    }

    private function api(string $method, string $path = '', array $data = []): TestResponse
    {
        return $this->actingAs($this->driver, 'api-drivers')->json($method, self::URL.$path, $data);
    }

    private function own(array $attrs = []): RentalListing
    {
        return $this->listing($attrs + ['driver_id' => $this->driver->id]);
    }

    private function photos(string ...$positions): array
    {
        return array_map(fn ($p) => ['url' => "https://files.ouego.test/new-{$p}.jpg", 'position' => $p], $positions);
    }

    /** @test */
    public function a_driver_creates_a_draft_for_his_vehicle()
    {
        $car = Engin::create(['driver_id' => $this->driver->id]);

        $id = $this->api('POST', '', [
            'engin_id' => $car->id,
            'day_price' => 60000,
            'photos' => $this->photos('front'),
            // Champs réservés à Ouego : ignorés
            'status' => RentalListing::PUBLISHED,
            'is_new_verified' => true,
        ])->assertOk()->assertJsonPath('data.status', 'DRAFT')->json('data.id');

        $listing = RentalListing::findOrFail($id);
        $this->assertSame(60000, $listing->day_price);
        $this->assertSame($this->driver->id, $listing->driver_id);
        $this->assertFalse($listing->is_new_verified);
        $this->assertCount(1, $listing->photos);
    }

    /** @test */
    public function a_vehicle_has_only_one_listing_and_belongs_to_its_driver()
    {
        $this->api('POST', '', ['engin_id' => $this->own()->engin_id])
            ->assertStatus(400)->assertJsonPath('message', 'Ce véhicule a déjà une annonce');

        $this->api('POST', '', ['engin_id' => $this->listing()->engin_id])->assertNotFound();
    }

    /** @test */
    public function a_driver_only_sees_and_changes_his_own_listings()
    {
        $mine = $this->own();
        $other = $this->listing();

        $this->assertSame([$mine->id], array_column($this->api('GET')->assertOk()->json('data'), 'id'));
        $this->api('GET', "/{$mine->id}")->assertOk()->assertJsonCount(4, 'data.photos');
        $this->api('GET', "/{$other->id}")->assertNotFound();
        $this->api('PUT', "/{$other->id}", ['day_price' => 1])->assertNotFound();
        foreach (['submit', 'suspend', 'resume'] as $action) {
            $this->api('PUT', "/{$other->id}/{$action}")->assertNotFound();
        }
        $this->assertSame(50000, $other->fresh()->day_price);
    }

    /**
     * @test
     * @dataProvider invalidFields
     */
    public function invalid_values_are_rejected(array $data)
    {
        $listing = $this->own(['status' => RentalListing::DRAFT]);

        $response = $this->api('PUT', "/{$listing->id}", $data)->assertStatus(422)->assertJsonPath('success', false);
        // Affiché tel quel par l'app
        $this->assertDoesNotMatchRegularExpression('/\b(The|field|must)\b/', $response->json('message'));
        $this->assertSame(1, $listing->fresh()->revision);
    }

    public static function invalidFields(): array
    {
        $conditions = ['fuel' => 'customer', 'usage_zone' => 'city'];

        return [
            'prix nul' => [['day_price' => 0]],
            'prix de nuit nul' => [['night_price' => 0]],
            'durée minimale de 366 jours' => [['min_days' => 366]],
            'maximum sous le minimum' => [['min_days' => 5, 'max_days' => 4]],
            'maximum sous le minimum enregistré' => [['max_days' => 0]],
            '8 jours de remise en état' => [['turnaround_days' => 8]],
            'état inconnu' => [['condition' => 'comme neuf']],
            'position de photo inconnue' => [['photos' => [['url' => 'https://a.test/1.jpg', 'position' => 'toit']]]],
            '11 photos' => [['photos' => array_fill(0, 11, ['url' => 'https://a.test/1.jpg', 'position' => 'side'])]],
            'description trop longue' => [['description' => str_repeat('a', 501)]],
            'distance nulle' => [['max_distance_km' => 0]],
            'latitude impossible' => [['departure_latitude' => 95, 'departure_longitude' => -4]],
            'latitude sans longitude' => [['departure_latitude' => 5.3]],
            'carburant inconnu' => [['conditions' => ['fuel' => 'moitié'] + $conditions]],
            'document qui n\'est pas un PDF' => [['conditions' => ['document_url' => 'https://a.test/contrat.docx'] + $conditions]],
            'vidéo de 31 secondes' => [['video_url' => 'https://a.test/v.mp4', 'video_duration_seconds' => 31]],
            'vidéo sans durée' => [['video_url' => 'https://a.test/v.mp4']],
            'vidéo non http' => [['video_url' => 'javascript://a.test/v.mp4', 'video_duration_seconds' => 10]],
            'texte trop long' => [['conditions' => ['text' => str_repeat('a', 1001)] + $conditions]],
        ];
    }

    /**
     * @test
     * @dataProvider missingContent
     */
    public function submit_requires_a_complete_listing(string $missing, array $listingAttrs = [], array $carAttrs = [], ?array $removedPhotos = null, array $modelAttrs = [])
    {
        $this->fakeGoogle();
        $listing = $this->own(['status' => RentalListing::DRAFT] + $listingAttrs);
        Engin::whereKey($listing->engin_id)->update($carAttrs + ['updated_at' => now()]);
        if ($removedPhotos) {
            $listing->photos()->whereIn('position', $removedPhotos)->delete();
        }
        if ($modelAttrs) {
            TypeEnginModel::where('slug', '6-roues-8m3')->update($modelAttrs);
        }

        $response = $this->api('PUT', "/{$listing->id}/submit")->assertStatus(422);

        $this->assertContains($missing, $response->json('data.missing'));
        // Chaque élément manquant est expliqué, et le message affiché le reprend
        $detail = collect($response->json('data.missing_details'))->firstWhere('code', $missing);
        $this->assertNotEmpty($detail['message']);
        $this->assertStringContainsString($detail['message'], $response->json('message'));
        $this->assertSame(RentalListing::DRAFT, $listing->fresh()->status);
    }

    public static function missingContent(): array
    {
        return [
            'prix' => ['day_price', ['day_price' => null]],
            'année' => ['year', [], ['date_mise_en_production' => null]],
            'état' => ['condition', ['condition' => null]],
            'charge utile' => ['payload_tonnes', ['payload_tonnes' => null]],
            'volume de benne' => ['bucket_volume_m3', ['bucket_volume_m3' => null]],
            'conditions' => ['conditions.fuel', ['conditions' => ['usage_zone' => 'city']]],
            'photo arrière' => ['photos.back', [], [], ['back']],
            'intérieur ou benne' => ['photos.interior', [], [], ['bucket']],
            'moins de 4 photos' => ['photos', [], [], ['back']],
            'point de départ' => ['departure', ['departure_latitude' => null, 'departure_longitude' => null]],
            'adresse du point de départ' => ['departure', ['departure_address' => null]],
            'immatriculation' => ['immatriculation', [], ['immatriculation' => null]],
            'numéro de carte grise' => ['carte_grise', [], ['numero_carte_grise' => null]],
            'document de carte grise' => ['carte_grise', [], ['car_docs' => '[]']],
            'prix au km du modèle' => ['model_km_price', [], [], null, ['transport_km_price' => null]],
            'modèle' => ['model', [], ['type_engin_model_slug' => null]],
        ];
    }

    /**
     * @test
     * @dataProvider explainedGaps
     */
    public function the_driver_is_told_what_to_fix_and_where(array $carAttrs, array $modelAttrs, string $target, string $expected)
    {
        $listing = $this->own(['status' => RentalListing::DRAFT, 'city' => 'Abidjan']);
        Engin::whereKey($listing->engin_id)->update($carAttrs + ['updated_at' => now()]);
        TypeEnginModel::where('slug', '6-roues-8m3')->update($modelAttrs + ['updated_at' => now()]);

        $response = $this->api('PUT', "/{$listing->id}/submit")->assertStatus(422)
            ->assertJsonPath('data.missing_details.0.target', $target);

        $this->assertStringStartsWith($expected, $response->json('message'));
        $this->assertStringContainsString($target === 'support' ? 'contacter le support' : '« Mes véhicules »', $response->json('message'));
    }

    public static function explainedGaps(): array
    {
        return [
            'année' => [['date_mise_en_production' => null], [], 'vehicle', 'Année de mise en circulation manquante'],
            'numéro seul' => [['numero_carte_grise' => null], [], 'vehicle', 'Numéro de carte grise manquant'],
            'photo seule' => [['car_docs' => '[]'], [], 'vehicle', 'Photo de la carte grise manquante'],
            'numéro et photo' => [['numero_carte_grise' => null, 'car_docs' => null], [], 'vehicle', 'Carte grise manquante'],
            'prix au km' => [[], ['transport_km_price' => null], 'support', 'Le prix au kilomètre'],
        ];
    }

    /** @test */
    public function a_vehicle_is_checked_before_creating_its_listing()
    {
        $listing = $this->own(['status' => RentalListing::DRAFT]);
        $car = $listing->engin;
        $path = "/check-vehicle/{$car->id}";

        // Une annonce existe déjà : l'app la rouvre
        $this->api('GET', $path)->assertOk()->assertJsonPath('message', 'Ce véhicule a déjà une annonce')
            ->assertJsonPath('data', ['can_create' => false, 'listing' => ['id' => $listing->id, 'status' => 'DRAFT'], 'missing_details' => []]);

        $listing->photos()->delete();
        RentalListing::whereKey($listing->id)->delete();
        $this->api('GET', $path)->assertOk()
            ->assertJsonPath('data', ['can_create' => true, 'listing' => null, 'missing_details' => []]);

        TypeEnginModel::where('slug', '6-roues-8m3')->update(['transport_km_price' => null]);
        $this->api('GET', $path)->assertOk()->assertJsonPath('data.can_create', false)
            ->assertJsonPath('data.missing_details.0.target', 'support');

        $bare = Engin::create(['driver_id' => $this->driver->id]);
        $response = $this->api('GET', "/check-vehicle/{$bare->id}")->assertOk()->assertJsonPath('data.can_create', false);
        $this->assertSame(['year', 'immatriculation', 'carte_grise', 'model'], array_column($response->json('data.missing_details'), 'code'));
        $this->assertStringContainsString('Carte grise manquante', $response->json('message'));
        // La vérification n'écrit rien
        $this->assertFalse(RentalListing::where('engin_id', $bare->id)->exists());
    }

    /** @test */
    public function only_the_owner_checks_a_vehicle()
    {
        $this->api('GET', "/check-vehicle/{$this->listing()->engin_id}")->assertNotFound()
            ->assertJsonPath('message', 'Véhicule introuvable');
        $this->app['auth']->forgetGuards();
        $this->getJson(self::URL.'/check-vehicle/1')->assertUnauthorized();
    }

    /** @test */
    public function vehicle_gaps_are_known_as_soon_as_the_draft_is_created()
    {
        $car = Engin::create(['driver_id' => $this->driver->id]);

        $response = $this->api('POST', '', ['engin_id' => $car->id])->assertOk();
        $vehicle = collect($response->json('data.missing_details'))->where('target', 'vehicle')->pluck('code')->all();
        $this->assertEqualsCanonicalizing(['year', 'immatriculation', 'carte_grise', 'model'], $vehicle);

        $this->api('GET', "/{$this->own()->id}")->assertOk()->assertJsonPath('data.missing_details', []);
    }

    /** @test */
    public function the_max_distance_is_optional()
    {
        $this->fakeGoogle();
        $draft = $this->own(['status' => RentalListing::DRAFT, 'max_distance_km' => null]);
        $this->api('PUT', "/{$draft->id}/submit")->assertOk()->assertJsonPath('data.status', 'PENDING_REVIEW');

        // L'effacer sur une annonce en ligne lève la limite, sans nouvelle validation
        $online = $this->own(['max_distance_km' => 30]);
        $this->api('PUT', "/{$online->id}", ['max_distance_km' => null])->assertOk()
            ->assertJsonPath('data.status', 'PUBLISHED')->assertJsonPath('data.max_distance_km', null);
    }

    /** @test */
    public function the_bucket_volume_is_only_required_for_tippers()
    {
        $this->fakeGoogle();
        $listing = $this->own(['status' => RentalListing::DRAFT, 'bucket_volume_m3' => null]);
        Engin::whereKey($listing->engin_id)->update(['type_engin' => 'camion-plateau-standard']);

        $this->api('PUT', "/{$listing->id}/submit")->assertOk();
    }

    /** @test */
    public function a_complete_listing_goes_to_review()
    {
        $this->fakeGoogle();
        $listing = $this->own([
            'status' => RentalListing::REJECTED, 'city' => null, 'reviewed_by' => 3, 'reviewed_at' => now(),
            'rejection_reason' => 'Photos floues', 'decision_notified_at' => now(),
        ]);

        $this->api('PUT', "/{$listing->id}/submit")->assertOk()->assertJsonPath('data.status', 'PENDING_REVIEW');

        $listing->refresh();
        $this->assertNotNull($listing->submitted_at);
        $this->assertSame('Abidjan', $listing->city);
        $this->assertNull($listing->reviewed_by);
        $this->assertNull($listing->reviewed_at);
        $this->assertNull($listing->rejection_reason);
        $this->assertNull($listing->decision_notified_at);
    }

    /** @test */
    public function a_listing_is_submitted_even_when_google_is_down()
    {
        Http::fake(['*' => Http::response('', 500)]);
        $listing = $this->own(['status' => RentalListing::DRAFT, 'city' => null]);

        $this->api('PUT', "/{$listing->id}/submit")->assertOk();
        $this->assertNull($listing->fresh()->city);
    }

    /** @test */
    public function only_drafts_and_rejected_listings_can_be_submitted()
    {
        $this->fakeGoogle();
        foreach ([RentalListing::PENDING_REVIEW, RentalListing::PUBLISHED, RentalListing::SUSPENDED] as $status) {
            $listing = $this->own(['status' => $status]);
            $this->api('PUT', "/{$listing->id}/submit")->assertStatus(400);
            $this->assertSame($status, $listing->fresh()->status);
        }
    }

    /**
     * @test
     * @dataProvider reviewedChanges
     */
    public function changing_price_photos_condition_or_capacity_returns_to_review(array $change)
    {
        foreach ([RentalListing::PUBLISHED, RentalListing::SUSPENDED] as $status) {
            $listing = $this->own(['status' => $status, 'reviewed_at' => now(), 'decision_notified_at' => now()]);

            $this->api('PUT', "/{$listing->id}", $change)->assertOk()->assertJsonPath('data.status', 'PENDING_REVIEW');
            $this->assertNull($listing->fresh()->decision_notified_at);
        }
    }

    public static function reviewedChanges(): array
    {
        return [
            'prix jour' => [['day_price' => 55000]],
            'prix nuit' => [['night_price' => 30000]],
            'état' => [['condition' => 'new']],
            'charge utile' => [['payload_tonnes' => 12]],
            'volume' => [['bucket_volume_m3' => 9]],
            'vidéo' => [['video_url' => 'https://files.ouego.test/tour.mp4', 'video_duration_seconds' => 30]],
            'PDF des conditions' => [['conditions' => ['fuel' => 'customer', 'usage_zone' => 'city', 'document_url' => 'https://files.ouego.test/o/docs%2FContrat.PDF?alt=media']]],
            'photos' => [['photos' => array_map(
                fn ($p) => ['url' => "https://files.ouego.test/new-{$p}.jpg", 'position' => $p],
                ['front', 'back', 'side', 'bucket'],
            )]],
        ];
    }

    /** @test */
    public function changing_the_condition_cancels_the_new_vehicle_check()
    {
        $listing = $this->own(['condition' => 'new', 'is_new_verified' => true]);

        $this->api('PUT', "/{$listing->id}", ['condition' => 'good'])->assertOk();

        $this->assertFalse($listing->fresh()->is_new_verified);
    }

    /** @test */
    public function the_video_is_shown_then_removed()
    {
        $listing = $this->own(['status' => RentalListing::DRAFT]);

        $this->api('PUT', "/{$listing->id}", ['video_url' => 'https://files.ouego.test/tour.mp4', 'video_duration_seconds' => 28])
            ->assertOk()->assertJsonPath('data.video', ['url' => 'https://files.ouego.test/tour.mp4', 'duration_seconds' => 28]);
        $this->api('PUT', "/{$listing->id}", ['video_url' => null])->assertOk()->assertJsonPath('data.video', null);
        $this->assertNull($listing->fresh()->video_duration_seconds);
    }

    /** @test */
    public function driver_hours_and_late_fees_are_ignored()
    {
        $old = ['fuel' => 'customer', 'usage_zone' => 'city', 'day_start' => '07:00', 'day_end' => '18:00', 'late_fee_per_day' => 10000];
        $listing = $this->own(['conditions' => $old]);
        $expected = ['fuel' => 'customer', 'usage_zone' => 'city'];

        // Annonce enregistrée avant leur retrait, puis ancienne version de l'app qui les envoie encore
        $this->assertEquals($expected, $this->api('GET', "/{$listing->id}")->assertOk()->json('data.conditions'));
        $this->api('PUT', "/{$listing->id}", ['conditions' => $old])->assertOk();
        $this->assertEquals($expected, $listing->fresh()->conditions);
    }

    /** @test */
    public function other_changes_keep_the_listing_published()
    {
        $listing = $this->own();
        $samePhotos = $listing->photos->map->only(['url', 'position'])->all();

        $this->api('PUT', "/{$listing->id}", [
            'description' => 'Camion entretenu chaque mois', 'turnaround_days' => 2, 'day_price' => 50000,
            'payload_tonnes' => 10, 'photos' => $samePhotos,
        ])->assertOk()->assertJsonPath('data.status', 'PUBLISHED');

        $this->assertSame(2, $listing->fresh()->turnaround_days);
    }

    /** @test */
    public function a_published_listing_cannot_become_incomplete()
    {
        $listing = $this->own();

        $this->api('PUT', "/{$listing->id}", ['day_price' => null])->assertStatus(422);
        $this->api('PUT', "/{$listing->id}", ['photos' => $this->photos('front')])->assertStatus(422);

        $listing->refresh();
        $this->assertSame([50000, RentalListing::PUBLISHED, 4], [$listing->day_price, $listing->status, $listing->photos()->count()]);
    }

    /** @test */
    public function every_driver_edit_increments_the_revision()
    {
        $listing = $this->own(['status' => RentalListing::PENDING_REVIEW]);

        $this->api('PUT', "/{$listing->id}", ['description' => 'Nouveau texte'])->assertOk();
        $this->assertSame(2, $listing->fresh()->revision);

        $this->api('PUT', "/{$listing->id}", ['photos' => $this->photos('front', 'back', 'side', 'bucket')])->assertOk();
        $this->assertSame(3, $listing->fresh()->revision);
    }

    /** @test */
    public function moving_the_departure_point_updates_the_city()
    {
        $this->fakeGoogle(city: 'Bouaké');
        $listing = $this->own();

        $this->api('PUT', "/{$listing->id}", ['departure_latitude' => 7.69, 'departure_longitude' => -5.03])->assertOk();

        $this->assertSame('Bouaké', $listing->fresh()->city);
    }

    /** @test */
    public function changing_the_vehicle_plate_returns_the_listing_to_review()
    {
        $listing = $this->own();

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/cars/{$listing->engin_id}/update", ['color' => 'rouge'])->assertOk();
        $this->assertSame(RentalListing::PUBLISHED, $listing->fresh()->status);

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/cars/{$listing->engin_id}/update", ['immatriculation' => '9999ZZ01'])->assertOk();
        $this->assertSame(RentalListing::PENDING_REVIEW, $listing->fresh()->status);
        $this->assertSame(2, $listing->fresh()->revision);
    }

    /**
     * @test
     * @testWith ["PUBLISHED"]
     *           ["SUSPENDED"]
     *           ["PENDING_REVIEW"]
     */
    public function a_vehicle_made_incomplete_returns_the_listing_to_draft(string $status)
    {
        $listing = $this->own(['status' => $status]);

        $listing->engin->update(['numero_carte_grise' => null]);
        $this->assertSame([RentalListing::DRAFT, 2], [$listing->fresh()->status, $listing->fresh()->revision]);

        $this->api('PUT', "/{$listing->id}/submit")->assertStatus(422)->assertJsonPath('data.missing', ['carte_grise']);
        $listing->engin->update(['numero_carte_grise' => 'CG-2']);
        $this->api('PUT', "/{$listing->id}/submit")->assertOk()->assertJsonPath('data.status', 'PENDING_REVIEW');
    }

    /** @test */
    public function a_vehicle_change_does_not_submit_a_draft()
    {
        $listing = $this->own(['status' => RentalListing::DRAFT]);

        $listing->engin->update(['immatriculation' => '9999ZZ02']);

        $this->assertSame(RentalListing::DRAFT, $listing->fresh()->status);
    }

    /** @test */
    public function a_listing_is_suspended_and_resumed()
    {
        $listing = $this->own();

        $this->api('PUT', "/{$listing->id}/suspend")->assertOk()->assertJsonPath('data.status', 'SUSPENDED');
        $this->api('PUT', "/{$listing->id}/resume")->assertOk()->assertJsonPath('data.status', 'PUBLISHED');
    }

    /** @test */
    public function resume_only_works_from_suspended()
    {
        foreach ([RentalListing::DRAFT, RentalListing::PENDING_REVIEW, RentalListing::REJECTED] as $status) {
            $listing = $this->own(['status' => $status]);
            $this->api('PUT', "/{$listing->id}/resume")->assertStatus(400);
            $this->api('PUT', "/{$listing->id}/suspend")->assertStatus(400);
            $this->assertSame($status, $listing->fresh()->status);
        }
    }

    /** Écrite par le dashboard : suspendue avec un motif. */
    private function suspendedByOuego(): RentalListing
    {
        return $this->own(['status' => RentalListing::SUSPENDED, 'rejection_reason' => 'Pneus usés', 'reviewed_at' => now(), 'decision_notified_at' => now()]);
    }

    /** @test */
    public function a_listing_suspended_by_ouego_cannot_be_put_back_or_deleted_by_its_driver()
    {
        $listing = $this->suspendedByOuego();
        $message = 'Annonce suspendue par Ouego. Contactez le support pour la remettre en ligne';

        $this->api('GET', "/{$listing->id}")->assertOk()->assertJsonPath('data.rejection_reason', 'Pneus usés');
        $this->api('PUT', "/{$listing->id}/resume")->assertStatus(400)->assertJsonPath('message', $message);
        $this->api('DELETE', "/{$listing->id}")->assertStatus(400)->assertJsonPath('message', $message);
        $this->api('PUT', "/{$listing->id}/submit")->assertStatus(400);

        $this->assertSame(RentalListing::SUSPENDED, $listing->fresh()->status);
    }

    /**
     * Corriger l'annonce ou le véhicule ne fait pas oublier la suspension : l'admin relit puis remet en ligne.
     *
     * @test
     */
    public function changes_do_not_lift_a_suspension_by_ouego()
    {
        $listing = $this->suspendedByOuego();

        $this->api('PUT', "/{$listing->id}", ['day_price' => 55000])->assertOk()->assertJsonPath('data.status', 'SUSPENDED');
        $listing->engin->update(['immatriculation' => '9999ZZ02']);
        $listing->engin->update(['numero_carte_grise' => null]);

        $listing->refresh();
        $this->assertSame([RentalListing::SUSPENDED, 'Pneus usés', 55000, 4],
            [$listing->status, $listing->rejection_reason, $listing->day_price, $listing->revision]);
    }

    /** @test */
    public function a_listing_without_rental_is_deleted_and_the_vehicle_can_be_listed_again()
    {
        foreach ([RentalListing::DRAFT, RentalListing::PENDING_REVIEW, RentalListing::PUBLISHED, RentalListing::REJECTED, RentalListing::SUSPENDED] as $status) {
            $listing = $this->own(['status' => $status]);
            $listing->unavailabilities()->create(['start_date' => '2027-02-01', 'end_date' => '2027-02-02']);

            $this->api('DELETE', "/{$listing->id}")->assertOk()->assertJsonPath('message', 'Annonce supprimée avec succès');

            $this->assertModelMissing($listing);
            $this->assertSame(0, $listing->photos()->count() + $listing->unavailabilities()->count());
            $this->api('POST', '', ['engin_id' => $listing->engin_id])->assertOk();
        }
    }

    /** @test */
    public function a_listing_with_a_current_or_coming_rental_is_not_deleted()
    {
        foreach (Rental::IN_PROGRESS as $status) {
            $listing = $this->listing();
            $this->rental($status, ['rental_listing_id' => $listing->id]);

            $this->actingAs($listing->driver, 'api-drivers')->deleteJson(self::URL."/{$listing->id}")
                ->assertStatus(400)
                ->assertJsonPath('message', 'Ce véhicule a une réservation en cours ou à venir : vous pourrez supprimer l\'annonce une fois la location terminée');

            $this->assertSame(RentalListing::PUBLISHED, $listing->fresh()->status);
        }
    }

    /** @test */
    public function a_listing_with_only_past_rentals_is_archived_and_leaves_the_driver_s_list()
    {
        foreach ([Rental::FINISHED, Rental::CLOSED, Rental::CANCELLED] as $status) {
            $listing = $this->listing();
            $rental = $this->rental($status, ['rental_listing_id' => $listing->id]);
            $this->driver = $listing->driver;

            $this->api('DELETE', "/{$listing->id}")->assertOk()->assertJsonPath('message', 'Annonce supprimée avec succès');

            $this->assertSame(RentalListing::ARCHIVED, $listing->fresh()->status);
            $this->assertSame($listing->id, $rental->fresh()->rental_listing_id);
            $this->assertCount(4, $listing->photos);
            $this->assertSame([], $this->api('GET')->assertOk()->json('data'));
            foreach ([['GET', ''], ['PUT', ''], ['PUT', '/submit'], ['PUT', '/resume'], ['DELETE', '']] as [$method, $action]) {
                $this->api($method, "/{$listing->id}{$action}")->assertNotFound();
            }
        }
    }

    /** @test */
    public function a_vehicle_whose_listing_is_archived_gets_a_single_new_one()
    {
        $archived = $this->own(['status' => RentalListing::ARCHIVED]);

        $this->api('GET', "/check-vehicle/{$archived->engin_id}")->assertOk()
            ->assertJsonPath('data.can_create', true)->assertJsonPath('data.listing', null);
        $new = $this->api('POST', '', ['engin_id' => $archived->engin_id])->assertOk()->json('data.id');

        $this->assertNotSame($archived->id, $new);
        $this->api('POST', '', ['engin_id' => $archived->engin_id])
            ->assertStatus(400)->assertJsonPath('message', 'Ce véhicule a déjà une annonce');
    }

    /** @test */
    public function deleting_a_listing_does_not_lift_its_search_penalty()
    {
        $until = now()->addDays(10)->startOfSecond();
        $listing = $this->own(['demoted_until' => $until]);
        $this->rental(Rental::CANCELLED, ['rental_listing_id' => $listing->id]);

        $this->api('DELETE', "/{$listing->id}")->assertOk();
        $new = $this->api('POST', '', ['engin_id' => $listing->engin_id])->assertOk()->json('data.id');

        $this->assertTrue($until->equalTo(RentalListing::findOrFail($new)->demoted_until));
    }

    /** @test */
    public function a_driver_cannot_delete_the_listing_of_another()
    {
        $other = $this->listing();

        $this->api('DELETE', "/{$other->id}")->assertNotFound();

        $this->assertModelExists($other);
    }
}
