<?php

namespace Tests\Unit\Rentals;

use App\Models\Rental;
use App\Models\TypeEnginModel;
use App\Rentals\RentalPricing;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class RentalPricingTest extends TestCase
{
    /** @test */
    public function days_are_counted_with_both_ends()
    {
        $this->assertSame(3, RentalPricing::days(Carbon::parse('2027-01-10'), Carbon::parse('2027-01-12')));
        $this->assertSame(1, RentalPricing::days(Carbon::parse('2027-01-10'), Carbon::parse('2027-01-10')));
        // L'heure reçue ne change pas le nombre de jours
        $this->assertSame(3, RentalPricing::days(Carbon::parse('2027-01-10 18:00'), Carbon::parse('2027-01-12 07:00')));
    }

    /** @test */
    public function the_example_of_the_specification_gives_the_right_amounts()
    {
        $quote = RentalPricing::quote(50000, null, Rental::SHIFT_DAY, 3, 12.0, 1000, 5000);

        $this->assertSame([
            'days' => 3,
            'unit_price' => 50000,
            'rental_amount' => 150000,
            'distance_km' => 12.0,
            'km_price' => 1000,
            'delivery_amount' => 24000,
            'total_amount' => 174000,
            'commission_amount' => 5000,
            'driver_amount' => 169000,
        ], $quote->toArray());
    }

    /**
     * @test
     * @dataProvider shifts
     */
    public function the_unit_price_depends_on_the_shift(?int $nightPrice, string $shift, int $expected)
    {
        $this->assertSame($expected, RentalPricing::quote(50000, $nightPrice, $shift, 1, 0, 1000, 0)->unitPrice);
    }

    public static function shifts(): array
    {
        return [
            'jour' => [30000, Rental::SHIFT_DAY, 50000],
            'nuit' => [30000, Rental::SHIFT_NIGHT, 30000],
            'jour + nuit' => [30000, Rental::SHIFT_DOUBLE, 80000],
            'nuit sans prix de nuit' => [null, Rental::SHIFT_NIGHT, 50000],
            'jour + nuit sans prix de nuit' => [null, Rental::SHIFT_DOUBLE, 100000],
        ];
    }

    /** @test */
    public function the_distance_is_rounded_to_100_meters_and_the_delivery_up_to_the_franc()
    {
        $quote = RentalPricing::quote(50000, null, Rental::SHIFT_DAY, 1, 12.34, 333, 5000);

        $this->assertSame(12.3, $quote->distanceKm);
        $this->assertSame(8192, $quote->deliveryAmount);
    }

    /** @test */
    public function the_driver_never_owes_money_when_the_commission_exceeds_the_total()
    {
        $this->assertSame(0, RentalPricing::quote(3000, null, Rental::SHIFT_DAY, 1, 0, 1000, 5000)->driverAmount);
    }

    /**
     * @test
     * @dataProvider kmPrices
     */
    public function the_km_price_comes_from_the_model(array $model, ?int $expected)
    {
        $this->assertSame($expected, RentalPricing::kmPrice(new TypeEnginModel($model)));
    }

    public static function kmPrices(): array
    {
        $prices = ['transport_km_price' => 1000, 'transport_km_price_with_vehicule' => 2500];

        return [
            'roule seul' => [$prices + ['transport_required_vehicule' => false], 1000],
            'doit être transporté' => [$prices + ['transport_required_vehicule' => true], 2500],
            'prix vide' => [['transport_required_vehicule' => false], null],
            'prix à zéro' => [['transport_km_price' => 0], null],
            'transporté sans prix de transport' => [['transport_required_vehicule' => true, 'transport_km_price' => 1000], null],
        ];
    }
}
