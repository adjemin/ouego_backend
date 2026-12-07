<?php

namespace Tests\Feature\Rentals;

use App\Models\Customer;
use App\Models\Rental;
use App\Rentals\Exceptions\RentalRefused;
use App\Rentals\RentalBooking;
use Carbon\Carbon;
use Tests\Support\CreatesRentals;
use Tests\Support\RunsConcurrently;
use Tests\TestCase;

class RentalConcurrencyTest extends TestCase
{
    use CreatesRentals, RunsConcurrently;

    protected $connectionsToTransact = [];

    /** @test */
    public function two_simultaneous_bookings_give_one_success_and_one_refusal()
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->openMarketplace();
        $this->fakeGoogle(12);
        $listing = $this->listing();

        $book = fn (Customer $customer) => fn () => app(RentalBooking::class)->create($customer, $listing, [
            'start_date' => '2026-12-15', 'end_date' => '2026-12-17', 'shift' => 'day', 'site_address' => 'Cocody',
            'latitude' => 5.36, 'longitude' => -3.98, 'accept_driver_expenses' => false, 'expected_total' => 174000,
            'listing_revision' => $listing->revision,
        ])->status;

        $results = $this->race($book($this->rentalCustomer()), $book($this->rentalCustomer()));

        $this->assertEqualsCanonicalizing(
            [Rental::PAYMENT_PENDING, RentalRefused::class.": Ce véhicule n'est plus disponible à ces dates"],
            $results,
        );
        $this->assertSame(1, Rental::count());
    }
}
