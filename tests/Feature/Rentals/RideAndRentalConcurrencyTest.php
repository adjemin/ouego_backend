<?php

namespace Tests\Feature\Rentals;

use App\Models\DeliveryType;
use App\Models\Order;
use App\Models\OrderInvitation;
use App\Models\Rental;
use App\Rentals\RentalBooking;
use Carbon\Carbon;
use Tests\Support\CreatesRentals;
use Tests\Support\RunsConcurrently;
use Tests\TestCase;

class RideAndRentalConcurrencyTest extends TestCase
{
    use CreatesRentals, RunsConcurrently;

    protected $connectionsToTransact = [];

    /**
     * Le plus rapide est ralenti au moment d'écrire, après ses contrôles ; l'autre commence à cet instant.
     *
     * @test
     * @testWith ["ride"]
     *           ["booking"]
     */
    public function a_booking_and_a_ride_accepted_together_give_one_winner(string $first)
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->openMarketplace();
        $this->fakeGoogle(12);
        $listing = $this->listing();
        $customer = $this->rentalCustomer();
        $order = Order::factory()->create([
            'customer_id' => $customer->id, 'status' => Order::PERFORMER_LOOKUP, 'delivery_type_code' => DeliveryType::TYPE_EXPRESS,
            'is_location' => false, 'is_draft' => false, 'is_completed' => false, 'order_date' => now(),
        ]);
        $invitation = OrderInvitation::create(['order_id' => $order->id, 'driver_id' => $listing->driver_id, 'is_waiting_acceptation' => true]);
        $driver = $listing->driver;

        $this->race(
            function () use ($first, $customer, $listing) {
                $first === 'booking' ? Rental::creating(function () {
                    usleep(600000);
                }) : usleep(250000);

                return app(RentalBooking::class)->create($customer, $listing, [
                    'start_date' => '2026-12-09', 'end_date' => '2026-12-09', 'shift' => 'day', 'start_time' => '14:00', 'site_address' => 'Cocody',
                    'latitude' => 5.36, 'longitude' => -3.98, 'expected_total' => 74000,
                    'listing_revision' => $listing->revision,
                ])->status;
            },
            function () use ($first, $driver, $invitation) {
                $first === 'ride' ? Order::updating(function () {
                    usleep(600000);
                }) : usleep(250000);

                return $this->actingAs($driver, 'api-drivers')->putJson("/api/v1/order_invitations/{$invitation->id}/accept")->status();
            },
        );

        $booked = Rental::count();
        $riding = Order::whereKey($order->id)->whereNotNull('driver_id')->count();
        $this->assertSame($first === 'booking' ? [1, 0] : [0, 1], [$booked, $riding]);
    }
}
