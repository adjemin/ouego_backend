<?php

namespace Tests\Feature\Rentals;

use App\Models\Order;
use App\Models\Setting;
use App\Models\TypeEngin;
use App\Models\TypeEnginModel;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Orders\Aggregats\AggregatOrderTestCase;

/** Ouverture du nouveau parcours : l'ancien ne garde que les locations de plus de 7 jours. */
class LegacyRentalGateTest extends AggregatOrderTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TypeEngin::firstOrCreate(['slug' => 'camion-benne'], ['name' => 'Camion benne', 'title' => 'Camion benne']);
        TypeEnginModel::create(['type_engin_slug' => 'camion-benne', 'title' => '6 roues', 'slug' => '6-roues', 'day_location_price' => 40000, 'currency_code' => 'XOF']);
    }

    private function open(bool $open): void
    {
        Setting::updateOrCreate(['name' => 'RENTAL_MARKETPLACE_ENABLED'], ['value' => $open ? '1' : '0']);
    }

    private function rent(string $end): TestResponse
    {
        return $this->createOrder([
            'service_slug' => 'location',
            'meta_data' => ['type_engin_slug' => 'camion-benne', 'engin_model' => '6-roues'],
            'quantity' => 1,
            'location_start_date' => '2026-10-10',
            'location_end_date' => $end,
            'route_points' => [$this->destination()],
        ]);
    }

    /** @test */
    public function short_rentals_leave_the_old_flow_once_the_marketplace_is_open()
    {
        $this->open(false);
        $this->rent('2026-10-16')->assertOk();
        $before = Order::findOrFail($this->rent('2026-10-17')->assertOk()->json('data.id'))->invoice->total;
        $count = Order::count();

        $this->open(true);
        $this->rent('2026-10-16')->assertStatus(400)->assertJsonPath('message', "Mettez à jour l'application pour louer un véhicule");
        $this->assertSame($count, Order::count());

        $after = Order::findOrFail($this->rent('2026-10-17')->assertOk()->json('data.id'))->invoice->total;
        $this->assertEquals($before, $after);
        $this->assertEquals(280000, $after);
    }
}
