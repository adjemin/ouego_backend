<?php

namespace Database\Factories;

use App\Models\Rental;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Trois jours à 50 000 XOF, chantier à 12 km : client 174 000, chauffeur 169 000.
 * L'annonce, le véhicule, le chauffeur et le client sont fournis par l'appelant.
 *
 * @extends Factory<Rental>
 */
class RentalFactory extends Factory
{
    protected $model = Rental::class;

    public function definition(): array
    {
        return [
            'reference' => Rental::generateReference(),
            'start_date' => '2027-01-10',
            'end_date' => '2027-01-12',
            'blocked_until' => fn (array $attrs) => $attrs['end_date'],
            'shift' => Rental::SHIFT_DAY,
            'days' => 3,
            'site_address' => 'Cocody, Abidjan',
            'site_latitude' => 5.36,
            'site_longitude' => -3.98,
            'site_city' => 'Abidjan',
            'unit_price' => 50000,
            'rental_amount' => 150000,
            'distance_km' => 12,
            'km_price' => 1000,
            'delivery_amount' => 24000,
            'total_amount' => 174000,
            'commission_amount' => 5000,
            'driver_amount' => 169000,
            'status' => Rental::CONFIRMED,
            'payment_expires_at' => now()->addMinutes(30),
        ];
    }
}
