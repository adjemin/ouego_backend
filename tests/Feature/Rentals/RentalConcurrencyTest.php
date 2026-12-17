<?php

namespace Tests\Feature\Rentals;

use App\Models\Customer;
use App\Models\Rental;
use App\Models\RentalExtension;
use App\Models\RentalListing;
use App\Rentals\Exceptions\RentalRefused;
use App\Rentals\ListingService;
use App\Rentals\RentalBooking;
use App\Rentals\RentalExtensions;
use App\Jobs\SendSms;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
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
            'start_date' => '2026-12-15', 'end_date' => '2026-12-17', 'shift' => 'day', 'start_time' => '14:00', 'site_address' => 'Cocody',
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

    /** @test */
    public function a_booking_and_a_deletion_of_the_listing_give_one_winner()
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->openMarketplace();
        $this->fakeGoogle(12);
        $listing = $this->listing();
        $customer = $this->rentalCustomer();

        $results = $this->race(
            function () use ($listing) {
                app(ListingService::class)->delete($listing);

                return 'deleted';
            },
            fn () => app(RentalBooking::class)->create($customer, $listing, [
                'start_date' => '2026-12-15', 'end_date' => '2026-12-17', 'shift' => 'day', 'start_time' => '14:00', 'site_address' => 'Cocody',
                'latitude' => 5.36, 'longitude' => -3.98, 'accept_driver_expenses' => false, 'expected_total' => 174000,
                'listing_revision' => $listing->revision,
            ])->status,
        );

        $won = array_values(array_intersect($results, ['deleted', Rental::PAYMENT_PENDING]));
        $this->assertCount(1, $won, implode(' | ', $results));
        $this->assertSame($won[0] === 'deleted' ? 0 : 1, RentalListing::count());
        $this->assertSame(RentalListing::count(), Rental::count());
    }

    /** @test */
    public function an_extension_and_a_booking_on_the_same_days_give_one_winner()
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->openMarketplace();
        $this->fakeGoogle(12);
        $listing = $this->listing(['max_days' => null]);
        $rental = $this->rental(Rental::ONGOING, [
            'rental_listing_id' => $listing->id, 'start_date' => '2026-12-08', 'end_date' => '2026-12-10', 'blocked_until' => '2026-12-10',
        ]);
        $customer = $this->rentalCustomer();
        Bus::fake([SendSms::class]);

        $results = $this->race(
            fn () => app(RentalExtensions::class)->request($rental, Carbon::parse('2026-12-12'), 100000)->status,
            fn () => app(RentalBooking::class)->create($customer, $listing, [
                'start_date' => '2026-12-11', 'end_date' => '2026-12-13', 'shift' => 'day', 'start_time' => '14:00', 'site_address' => 'Cocody',
                'latitude' => 5.36, 'longitude' => -3.98, 'accept_driver_expenses' => false, 'expected_total' => 174000,
                'listing_revision' => $listing->revision,
            ])->status,
        );

        $won = array_values(array_filter($results, fn (string $r) => in_array($r, [RentalExtension::PENDING, Rental::PAYMENT_PENDING], true)));
        $this->assertCount(1, $won, implode(' | ', $results));
    }
}
