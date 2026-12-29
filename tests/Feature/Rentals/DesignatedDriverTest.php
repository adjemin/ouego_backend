<?php

namespace Tests\Feature\Rentals;

use App\Events\RentalStatusUpdated;
use App\Jobs\SendSms;
use App\Models\CustomerNotification;
use App\Models\DeliveryType;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Rental;
use App\Models\RentalExtension;
use App\Models\RentalListing;
use App\Rentals\RentalAvailability;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Une réservation confiée à un autre conducteur n'occupe que son véhicule : le propriétaire peut louer les autres. */
class DesignatedDriverTest extends TestCase
{
    use CreatesRentals;

    private const KOFFI = ['designated_driver_name' => 'Koffi Yao', 'designated_driver_phone' => '+2250708091011'];

    private const NOBODY = ['designated_driver_name' => null, 'designated_driver_phone' => null];

    private RentalListing $first;

    private RentalListing $second;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendSms::class]);
        Event::fake([RentalStatusUpdated::class]);
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->first = $this->listing();
        $this->second = $this->listing(['driver_id' => $this->first->driver_id]);
    }

    private function rent(RentalListing $listing, string $start, string $end, array $attrs = [], string $status = Rental::CONFIRMED): Rental
    {
        return $this->rental($status, $attrs + ['rental_listing_id' => $listing->id, 'start_date' => $start, 'end_date' => $end]);
    }

    private function isFree(RentalListing $listing, string $start, string $end): bool
    {
        [$start, $end] = [Carbon::parse($start), Carbon::parse($end)];
        $availability = app(RentalAvailability::class);
        $free = $availability->isFree($listing, $start, $end);
        $this->assertSame($free, $availability->whereFree(RentalListing::query(), $start, $end)->whereKey($listing->id)->exists());

        return $free;
    }

    private function extension(Rental $rental, string $newEnd): RentalExtension
    {
        return $rental->extensions()->create([
            'previous_end_date' => $rental->end_date->toDateString(), 'new_end_date' => $newEnd,
            'days' => 3, 'unit_price' => 50000, 'amount' => 150000, 'respond_by' => now()->addHour(),
        ]);
    }

    private function designate(Rental $rental, array $data, ?Driver $as = null): TestResponse
    {
        return $this->actingAs($as ?? $rental->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/rentals/{$rental->id}/designated-driver", $data);
    }

    /** @test */
    public function a_designated_driver_leaves_the_owners_other_vehicles_free()
    {
        $this->rent($this->first, '2026-12-15', '2026-12-17', self::KOFFI);

        $this->assertTrue($this->isFree($this->second, '2026-12-15', '2026-12-17'));
        $this->assertFalse($this->isFree($this->first, '2026-12-17', '2026-12-18'));
    }

    /** @test */
    public function the_database_accepts_overlapping_rentals_only_with_a_designated_driver()
    {
        $this->rent($this->first, '2026-12-15', '2026-12-17', self::KOFFI);

        $this->assertTrue($this->rent($this->second, '2026-12-16', '2026-12-18')->exists);
    }

    /** @test */
    public function the_calendar_of_the_other_vehicle_ignores_the_rental()
    {
        $rental = $this->rent($this->first, '2026-12-15', '2026-12-16', self::KOFFI, Rental::ONGOING);
        $this->extension($rental, '2026-12-18');
        $days = fn (RentalListing $listing) => app(RentalAvailability::class)->unavailableDays($listing, Carbon::parse('2026-12-01'));

        $this->assertSame([], $days($this->second));
        $this->assertSame(['2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18'], $days($this->first));
    }

    /** @test */
    public function a_pending_extension_blocks_only_the_vehicle()
    {
        $this->extension($this->rent($this->first, '2026-12-15', '2026-12-17', self::KOFFI, Rental::ONGOING), '2026-12-20');

        $this->assertTrue($this->isFree($this->second, '2026-12-19', '2026-12-20'));
        $this->assertFalse($this->isFree($this->first, '2026-12-19', '2026-12-20'));
    }

    /** @test */
    public function the_rental_can_be_extended_while_the_owner_drives_another_vehicle()
    {
        $rental = $this->rent($this->first, '2026-12-15', '2026-12-17', self::KOFFI, Rental::ONGOING);
        $this->rent($this->second, '2026-12-18', '2026-12-20');
        $free = fn () => app(RentalAvailability::class)->isFreeForExtension($rental, Carbon::parse('2026-12-19'));

        $this->assertTrue($free());

        $rental->fill(self::NOBODY)->save();
        $this->assertFalse($free());
    }

    /** @test */
    public function the_owner_still_receives_rides()
    {
        $rental = $this->rent($this->first, '2026-12-09', '2026-12-10', self::KOFFI);
        $availability = app(RentalAvailability::class);
        $busy = function () use ($availability) {
            $busy = $availability->driverHasRental($this->first->driver_id, today(), today());
            $this->assertSame(! $busy, $availability->excludeDriversWithRental(Driver::query(), today(), today())
                ->whereKey($this->first->driver_id)->exists());

            return $busy;
        };

        $this->assertFalse($busy());

        $rental->fill(self::NOBODY)->save();
        $this->assertTrue($busy());
    }

    /** @test */
    public function the_owner_accepts_with_a_designated_driver_despite_a_ride()
    {
        $rental = $this->rent($this->first, '2026-12-09', '2026-12-10', [], Rental::REQUESTED);
        Order::factory()->create([
            'driver_id' => $this->first->driver_id, 'status' => Order::PERFORMER_FOUND, 'is_location' => false, 'is_draft' => false,
            'is_completed' => false, 'order_date' => now(), 'delivery_type_code' => DeliveryType::TYPE_EXPRESS,
        ]);
        $accept = fn (array $data) => $this->actingAs($rental->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/rentals/{$rental->id}/accept", $data);

        $accept([])->assertStatus(409);
        $accept(self::KOFFI)->assertOk()->assertJsonPath('data.designated_driver_name', 'Koffi Yao');
    }

    /** @test */
    public function a_driver_can_be_designated_after_the_acceptance()
    {
        foreach ([Rental::CONFIRMED, Rental::ONGOING] as $i => $status) {
            $day = '2026-12-1'.(5 + $i);
            $rental = $this->rent($this->first, $day, $day, [], $status);
            $this->assertFalse($this->isFree($this->second, $day, $day));

            $this->designate($rental, ['designated_driver_name' => 'Koffi Yao', 'designated_driver_phone' => '07 08 09 10 11'])
                ->assertOk()
                ->assertJsonPath('data.designated_driver_name', 'Koffi Yao')
                ->assertJsonPath('data.designated_driver_phone', '+2250708091011');

            $this->assertTrue($this->isFree($this->second, $day, $day));
            $this->assertSame(1, CustomerNotification::where(['data_id' => $rental->id, 'type' => 'rentals', 'title' => 'Conducteur modifié'])->count());
        }
        Event::assertDispatchedTimes(RentalStatusUpdated::class, 2);
    }

    /** @test */
    public function the_owner_can_drive_again_only_if_available()
    {
        $rental = $this->rent($this->first, '2026-12-15', '2026-12-17', self::KOFFI);
        $other = $this->rent($this->second, '2026-12-16', '2026-12-16');

        $this->designate($rental, self::NOBODY)->assertStatus(409);
        $this->assertSame('Koffi Yao', $rental->fresh()->designated_driver_name);

        $other->update(['status' => Rental::CANCELLED]);
        $this->designate($rental, self::NOBODY)->assertOk()->assertJsonPath('data.designated_driver_phone', null);
        $this->assertFalse($this->isFree($this->second, '2026-12-15', '2026-12-17'));
    }

    /** @test */
    public function a_driver_cannot_be_designated_before_the_acceptance_or_after_the_end()
    {
        foreach ([Rental::REQUESTED, Rental::FINISHED, Rental::CLOSED, Rental::CANCELLED] as $i => $status) {
            $day = '2026-12-2'.$i;
            $this->designate($this->rent($this->first, $day, $day, [], $status), self::KOFFI)->assertStatus(400);
        }
    }

    /** @test */
    public function another_owner_cannot_designate_a_driver()
    {
        $this->designate($this->rent($this->first, '2026-12-15', '2026-12-17'), self::KOFFI, $this->rentalDriver())->assertNotFound();
    }

    /** @test */
    public function the_designated_driver_must_be_complete_and_someone_else()
    {
        $rental = $this->rent($this->first, '2026-12-15', '2026-12-17');
        $own = ['designated_driver_name' => 'Moi', 'designated_driver_phone' => $rental->driver->phone];

        $this->designate($rental, [])->assertStatus(422);
        $this->designate($rental, ['designated_driver_name' => 'Koffi', 'designated_driver_phone' => null])->assertStatus(422);
        $this->designate($rental, ['designated_driver_name' => 'Koffi', 'designated_driver_phone' => '12'])->assertStatus(422);
        $this->designate($rental, $own)->assertStatus(422);

        $requested = $this->rent($this->second, '2026-12-20', '2026-12-20', [], Rental::REQUESTED);
        $this->actingAs($rental->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/rentals/{$requested->id}/accept", $own)->assertStatus(422);
    }
}
