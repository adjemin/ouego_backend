<?php

namespace Tests\Feature\Rentals;

use App\Models\Driver;
use App\Models\DriverNotification;
use App\Models\Engin;
use App\Models\RentalListing;
use App\Models\TypeEnginModel;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

class InviteDriversCommandTest extends TestCase
{
    use CreatesRentals;

    protected function setUp(): void
    {
        parent::setUp();

        TypeEnginModel::create(['type_engin_slug' => 'camion-benne', 'title' => '6 roues', 'slug' => '6-roues', 'day_location_price' => 40000]);
        TypeEnginModel::create(['type_engin_slug' => 'camion-benne', 'title' => '8 roues', 'slug' => '8-roues', 'day_location_price' => 0]);
    }

    private function car(Driver $driver, ?string $model = '6-roues'): Engin
    {
        return Engin::create(['driver_id' => $driver->id, 'type_engin' => 'camion-benne', 'type_engin_model_slug' => $model]);
    }

    /** @test */
    public function each_vehicle_gets_a_draft_and_each_driver_one_notification()
    {
        $driver = $this->rentalDriver();
        [$first, $second, $unknown] = [$this->car($driver), $this->car($driver, '8-roues'), $this->car($driver, null)];

        $this->artisan('rentals:invite-drivers')->assertSuccessful();
        $this->artisan('rentals:invite-drivers')->assertSuccessful();

        $listings = RentalListing::all()->keyBy('engin_id');
        $this->assertCount(3, $listings);
        $this->assertSame([40000, null, null], [$listings[$first->id]->day_price, $listings[$second->id]->day_price, $listings[$unknown->id]->day_price]);
        $this->assertSame([RentalListing::DRAFT, $driver->id, 0],
            [$listings[$first->id]->status, $listings[$first->id]->driver_id, $listings[$first->id]->photos()->count()]);
        $this->assertSame([$driver->id], DriverNotification::where('type', 'rental_listings')->pluck('driver_id')->all());
    }

    /** @test */
    public function other_drivers_and_existing_listings_are_left_alone()
    {
        $this->car($this->rentalDriver(['services' => ['course']]));
        $this->car($this->rentalDriver(['is_active' => false]));
        $this->car($this->rentalDriver())->delete();
        $existing = $this->listing();

        $this->artisan('rentals:invite-drivers')->assertSuccessful();

        $this->assertSame([$existing->id], RentalListing::pluck('id')->all());
        $this->assertSame(RentalListing::PUBLISHED, $existing->fresh()->status);
        $this->assertSame(0, DriverNotification::count());
    }

    /** @test */
    public function a_dry_run_writes_nothing()
    {
        $this->car($this->rentalDriver());

        $this->artisan('rentals:invite-drivers --dry-run')->expectsOutputToContain('1 brouillon(s) à créer pour 1 chauffeur(s)')->assertSuccessful();

        $this->assertSame([0, 0], [RentalListing::count(), DriverNotification::count()]);
    }
}
