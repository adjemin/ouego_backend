<?php

namespace Tests\Feature\Rentals;

use App\Models\Customer;
use App\Models\DeliveryType;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderInvitation;
use App\Models\OrderItem;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\RoutePoint;
use App\Models\Service;
use App\Services\DriverAssignmentService;
use App\Services\DriverEnjourneeAssignmentService;
use App\Services\DriverEnSemaineAssignmentService;
use App\Services\DriverExpressAssignmentService;
use App\Services\DriverLocationAssignmentService;
use App\Services\DriverNuitAssignmentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Un chauffeur réservé ne reçoit ni n'accepte de course ou d'ancienne location sur les mêmes jours. */
class RentalVsOrdersTest extends TestCase
{
    use CreatesRentals;

    private Driver $driver;

    private RentalListing $listing;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        // Mercredi
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->driver = $this->rentalDriver([
            'services' => ['location', 'course'], 'is_available' => true, 'is_active' => true,
            'last_location_latitude' => 5.36, 'last_location_longitude' => -3.99,
            'last_location' => ['latitude' => 5.36, 'longitude' => -3.99],
        ]);
        $this->listing = $this->listing(['driver_id' => $this->driver->id]);
    }

    private function rent(string $start, string $end, string $status = Rental::CONFIRMED): Rental
    {
        return $this->rental($status, ['rental_listing_id' => $this->listing->id, 'start_date' => $start, 'end_date' => $end]);
    }

    private function order(array $attrs = []): Order
    {
        return Order::factory()->create($attrs + [
            'customer_id' => $this->rentalCustomer()->id, 'status' => Order::PERFORMER_LOOKUP, 'service_slug' => Service::COURSE,
            'delivery_type_code' => DeliveryType::TYPE_EXPRESS, 'is_location' => false, 'is_draft' => false,
            'is_completed' => false, 'order_date' => now(),
        ]);
    }

    private function legacyRental(string $start, string $end): Order
    {
        $order = $this->order(['service_slug' => Service::LOCATION, 'is_location' => true, 'delivery_type_code' => null]);
        OrderItem::create([
            'order_id' => $order->id, 'service_slug' => 'location', 'meta_data' => [], 'quantity' => 1,
            'location_start_date' => $start, 'location_end_date' => $end,
        ]);
        RoutePoint::create(['order_id' => $order->id, 'customer_id' => $order->customer_id, 'latitude' => 5.36, 'longitude' => -3.99, 'type' => 'source']);

        return $order;
    }

    private function accept(Order $order): TestResponse
    {
        $invitation = OrderInvitation::create([
            'order_id' => $order->id, 'driver_id' => $this->driver->id, 'is_waiting_acceptation' => true,
        ]);

        return $this->actingAs($this->driver, 'api-drivers')->putJson("/api/v1/order_invitations/{$invitation->id}/accept", ['latitude' => 5.3, 'longitude' => -4]);
    }

    /**
     * @test
     * @dataProvider rides
     */
    public function a_booked_driver_receives_no_ride(string $service, string $type, string $lastBusyDay)
    {
        $order = $this->order(['delivery_type_code' => $type]);
        $isFound = fn () => app($service)->findCourseNearestDrivers(Service::COURSE, 5.36, -3.99, 50, 10, $order->id)
            ->contains('id', $this->driver->id);

        $this->assertTrue($isFound());

        $rental = $this->rent($lastBusyDay, Carbon::parse($lastBusyDay)->addDay()->toDateString());
        $this->assertFalse($isFound());

        $rental->update(['status' => Rental::CANCELLED]);
        $this->assertTrue($isFound());

        $after = Carbon::parse($lastBusyDay)->addDay()->toDateString();
        $this->rent($after, $after);
        $this->assertTrue($isFound());
    }

    public static function rides(): array
    {
        return [
            'express' => [DriverExpressAssignmentService::class, DeliveryType::TYPE_EXPRESS, '2026-12-09'],
            'en journée' => [DriverEnjourneeAssignmentService::class, DeliveryType::TYPE_EN_JOURNEE, '2026-12-09'],
            'de nuit' => [DriverNuitAssignmentService::class, DeliveryType::TYPE_DE_NUIT, '2026-12-10'],
            'en semaine' => [DriverEnSemaineAssignmentService::class, DeliveryType::TYPE_DE_SEMAINE, '2026-12-12'],
        ];
    }

    /** @test */
    public function a_booked_driver_receives_no_legacy_rental_on_those_dates()
    {
        $this->rent('2026-12-20', '2026-12-22');
        $invited = fn (string $start, string $end) => app(DriverLocationAssignmentService::class)
            ->findEligibleDriversForLocation($this->legacyRental($start, $end));

        $this->assertSame([], $invited('2026-12-10', '2026-12-20'));
        $this->assertSame([], $invited('2026-12-22', '2027-01-05'));
        $this->assertSame([$this->driver->id], $invited('2026-12-23', '2027-01-05'));
    }

    /** @test */
    public function accepting_an_invitation_is_refused_when_a_rental_covers_the_days()
    {
        $this->mock(DriverAssignmentService::class)->shouldReceive('sendInvitations')->once();
        $this->rent('2026-12-09', '2026-12-10');
        $order = $this->order();

        $this->accept($order)->assertStatus(400)->assertJsonPath('message', 'Vous avez une location sur ces dates');

        $order->refresh();
        $this->assertSame([null, Order::PERFORMER_LOOKUP], [$order->driver_id, $order->status]);
        $invitation = OrderInvitation::sole();
        $this->assertFalse($invitation->is_waiting_acceptation);
        $this->assertNotNull($invitation->rejection_time);
        $this->assertNull($invitation->acceptation_time);
    }

    /** @test */
    public function a_legacy_rental_is_checked_on_its_own_dates()
    {
        $this->mock(DriverAssignmentService::class)->shouldReceive('sendInvitations')->once();
        $this->rent('2026-12-20', '2026-12-22');

        $this->accept($this->legacyRental('2026-12-12', '2026-12-20'))->assertStatus(400);
        $this->accept($order = $this->legacyRental('2026-12-23', '2027-01-05'))->assertOk();
        $this->assertSame($this->driver->id, $order->fresh()->driver_id);
    }

    /** @test */
    public function a_rental_on_other_days_does_not_prevent_a_ride()
    {
        $this->rent('2026-12-10', '2026-12-11');

        $this->accept($order = $this->order())->assertOk();

        $this->assertSame([$this->driver->id, Order::PERFORMER_FOUND], [$order->fresh()->driver_id, $order->fresh()->status]);
    }
}
