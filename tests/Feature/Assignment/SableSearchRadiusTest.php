<?php

namespace Tests\Feature\Assignment;

use App\Models\Carrier;
use App\Models\Driver;
use App\Models\DriverCarrier;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\RoutePoint;
use App\Models\Service;
use App\Services\DriverEnjourneeAssignmentService;
use App\Services\DriverEnSemaineAssignmentService;
use App\Services\DriverExpressAssignmentService;
use App\Services\DriverNuitAssignmentService;
use App\Services\NearestDriverAssignmentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Commandes de sable : les chauffeurs sont cherchés dans un rayon de 30 km autour de la carrière,
 * quel que soit le rayon demandé par l'appelant.
 */
class SableSearchRadiusTest extends TestCase
{
    private const SERVICES = [
        DriverExpressAssignmentService::class,
        DriverEnjourneeAssignmentService::class,
        DriverEnSemaineAssignmentService::class,
        DriverNuitAssignmentService::class,
    ];

    private Carrier $carrier;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        Carbon::setTestNow('2026-09-22 10:00:00'); // mardi

        Product::create(['name' => 'Sable', 'slug' => Product::SABLE_SLUG]);

        $this->carrier = Carrier::create([
            'name' => 'Carrière',
            'location_latitude' => 5.37,
            'location_longitude' => -4.00,
            'location' => ['latitude' => 5.37, 'longitude' => -4.00],
        ]);

        $this->order = Order::create([
            'reference' => Order::generateReference(),
            'status' => Order::PERFORMER_LOOKUP,
            'service_slug' => Service::AGREGATS_CONSTRUCTION,
            'currency_code' => 'XOF',
            'is_draft' => false,
        ]);
        OrderItem::create([
            'order_id' => $this->order->id,
            'service_slug' => Service::AGREGATS_CONSTRUCTION,
            'meta_data' => ['product_slug' => Product::SABLE_SLUG],
            'carrier_id' => $this->carrier->id,
        ]);
        RoutePoint::create(['order_id' => $this->order->id, 'type' => 'source', 'latitude' => 5.36, 'longitude' => -3.99]);

        // 1° de latitude ≈ 111 km
        $this->driver('à 5 km', 5.37 + 0.045);
        $this->driver('à 20 km', 5.37 + 0.18);
        $this->driver('à 29 km', 5.37 + 0.26);
        $this->driver('à 40 km', 5.37 + 0.36);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @test */
    public function sable_drivers_are_searched_within_30_km_of_the_carrier()
    {
        $this->assertSame(30, NearestDriverAssignmentService::SABLE_MAX_DISTANCE_KM);

        foreach (self::SERVICES as $service) {
            $this->assertSame(['à 20 km', 'à 29 km', 'à 5 km'], $this->selection($service), $service);
        }
    }

    /** @test */
    public function invitations_reach_sable_drivers_up_to_30_km()
    {
        $this->refreshPresence();
        app(DriverExpressAssignmentService::class)->assignAggregatNearestDrivers($this->order->fresh(), 10, 5);

        $invited = Driver::whereIn('id', $this->order->orderInvitations()->pluck('driver_id'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['à 20 km', 'à 29 km', 'à 5 km'], $invited);
    }

    private function selection(string $service): array
    {
        $this->refreshPresence();

        try {
            // Les appelants de production passent 10 km
            $ranking = app($service)->findAggregatNearestDrivers($this->carrier->id, $this->order->id, Service::AGREGATS_CONSTRUCTION, 50, 10);
        } catch (\Exception $e) {
            return [];
        }

        return Driver::whereIn('id', array_column($ranking, 'driver_id'))->pluck('name')->sort()->values()->all();
    }

    /**
     * La recherche compare updated_at à NOW() côté base, qui ignore l'horloge figée de Laravel.
     */
    private function refreshPresence(): void
    {
        DB::table('drivers')->update(['updated_at' => DB::raw('NOW()')]);
    }

    private function driver(string $name, float $latitude): Driver
    {
        $driver = Driver::factory()->create([
            'name' => $name,
            'phone' => '225'.crc32($name),
            'is_available' => true,
            'is_active' => true,
            'services' => [Service::AGREGATS_CONSTRUCTION],
            'current_balance' => 100,
            'rate' => 4,
            'last_location_latitude' => $latitude,
            'last_location_longitude' => -4.00,
            'last_location' => ['latitude' => $latitude, 'longitude' => -4.00],
        ]);

        DriverCarrier::create(['driver_id' => $driver->id, 'carrier_id' => $this->carrier->id]);

        return $driver;
    }
}
