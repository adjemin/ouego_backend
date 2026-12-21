<?php

namespace Database\Factories;

use App\Models\Engin;
use App\Models\RentalListing;
use App\Models\TypeEnginModel;
use App\Rentals\SafetyChecklist;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Annonce publiée et complète d'un camion-benne (50 000 XOF/jour, départ à Abidjan).
 *
 * @extends Factory<RentalListing>
 */
class RentalListingFactory extends Factory
{
    protected $model = RentalListing::class;

    public function definition(): array
    {
        return [
            'engin_id' => function (array $attrs) {
                TypeEnginModel::firstOrCreate(['slug' => '6-roues-8m3'], [
                    'type_engin_slug' => 'camion-benne',
                    'title' => '6 roues (8m3)',
                    'transport_km_price' => 1000,
                ]);

                return Engin::create([
                    'driver_id' => $attrs['driver_id'],
                    'immatriculation' => strtoupper($this->faker->unique()->bothify('####??##')),
                    'numero_carte_grise' => $this->faker->unique()->numerify('CG-########'),
                    'brand' => 'Renault',
                    'type_engin' => 'camion-benne',
                    'type_engin_model_slug' => '6-roues-8m3',
                    'date_mise_en_production' => '2020-01-01',
                    'car_docs' => ['https://files.ouego.test/carte-grise.pdf'],
                    'safety_checklist' => array_fill_keys(array_keys(SafetyChecklist::ITEMS), true),
                ])->id;
            },
            'day_price' => 50000,
            'min_days' => 1,
            'turnaround_days' => 0,
            'condition' => RentalListing::CONDITION_GOOD,
            'payload_tonnes' => 10,
            'bucket_volume_m3' => 8,
            'conditions' => ['fuel' => 'customer', 'usage_zone' => 'intercity'],
            'departure_address' => 'Koumassi, Abidjan',
            'departure_latitude' => 5.30,
            'departure_longitude' => -4.00,
            'city' => 'Abidjan',
            'max_distance_km' => 50,
            'status' => RentalListing::PUBLISHED,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (RentalListing $listing) {
            foreach (['front', 'back', 'side', 'bucket'] as $order => $position) {
                $listing->photos()->create([
                    'url' => "https://files.ouego.test/{$listing->id}-{$position}.jpg",
                    'position' => $position,
                    'sort_order' => $order,
                ]);
            }
        });
    }
}
