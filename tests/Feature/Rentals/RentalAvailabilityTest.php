<?php

namespace Tests\Feature\Rentals;

use App\Models\DeliveryType;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Rentals\RentalAvailability;
use Carbon\Carbon;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

class RentalAvailabilityTest extends TestCase
{
    use CreatesRentals;

    private RentalListing $listing;

    protected function setUp(): void
    {
        parent::setUp();

        // Mercredi
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->listing = $this->listing();
    }

    /** La recherche (whereFree) et la réservation (isFree) doivent toujours donner la même réponse. */
    private function assertFree(bool $expected, string $start, string $end, ?RentalListing $listing = null): void
    {
        $listing ??= $this->listing;
        $availability = app(RentalAvailability::class);
        [$start, $end] = [Carbon::parse($start), Carbon::parse($end)];

        $this->assertSame($expected, $availability->isFree($listing, $start, $end), "isFree {$start->toDateString()}");
        $this->assertSame(
            $expected,
            $availability->whereFree(RentalListing::query(), $start, $end)->whereKey($listing->id)->exists(),
            "whereFree {$start->toDateString()}",
        );
    }

    private function book(string $start, string $end, array $attrs = []): Rental
    {
        return $this->rental($attrs['status'] ?? Rental::CONFIRMED, $attrs + [
            'rental_listing_id' => $this->listing->id, 'start_date' => $start, 'end_date' => $end,
        ]);
    }

    private function order(array $attrs): Order
    {
        return Order::factory()->create($attrs + [
            'driver_id' => $this->listing->driver_id,
            'status' => Order::PERFORMER_FOUND,
            'is_location' => false,
            'is_draft' => false,
            'is_completed' => false,
            'order_date' => now(),
        ]);
    }

    private function legacyRental(string $start, string $end, array $attrs = []): Order
    {
        $order = $this->order($attrs + ['is_location' => true]);
        OrderItem::create([
            'order_id' => $order->id, 'service_slug' => 'location', 'meta_data' => [], 'quantity' => 1,
            'location_start_date' => $start, 'location_end_date' => $end,
        ]);

        return $order;
    }

    /** @test */
    public function a_vehicle_without_any_commitment_is_free()
    {
        $this->assertFree(true, '2026-12-09', '2026-12-15');
    }

    /** @test */
    public function an_active_rental_blocks_its_days_only()
    {
        $this->book('2026-12-15', '2026-12-17');

        $this->assertFree(false, '2026-12-17', '2026-12-18');
        $this->assertFree(false, '2026-12-14', '2026-12-15');
        $this->assertFree(false, '2026-12-16', '2026-12-16');
        $this->assertFree(true, '2026-12-13', '2026-12-14');
        $this->assertFree(true, '2026-12-18', '2026-12-19');
    }

    /** @test */
    public function dates_are_held_from_the_payment_and_released_by_a_cancellation()
    {
        $rental = $this->book('2026-12-15', '2026-12-17', ['status' => Rental::PAYMENT_PENDING]);
        $this->assertFree(false, '2026-12-15', '2026-12-15');

        $rental->update(['status' => Rental::CANCELLED]);
        $this->assertFree(true, '2026-12-15', '2026-12-15');
    }

    /** @test */
    public function the_turnaround_of_an_existing_rental_blocks_the_vehicle()
    {
        $this->book('2026-12-15', '2026-12-17', ['blocked_until' => '2026-12-19']);

        $this->assertFree(false, '2026-12-19', '2026-12-20');
        $this->assertFree(true, '2026-12-20', '2026-12-21');
    }

    /** @test */
    public function the_turnaround_of_the_new_rental_must_also_fit()
    {
        $this->listing->update(['turnaround_days' => 2]);
        $this->book('2026-12-15', '2026-12-17');

        $this->assertFree(false, '2026-12-11', '2026-12-13');
        $this->assertFree(true, '2026-12-11', '2026-12-12');
    }

    /** @test */
    public function the_driver_is_busy_with_another_vehicle_but_not_during_its_turnaround()
    {
        $this->book('2026-12-15', '2026-12-17', ['blocked_until' => '2026-12-19']);
        $second = $this->listing(['driver_id' => $this->listing->driver_id]);

        $this->assertFree(false, '2026-12-17', '2026-12-18', $second);
        $this->assertFree(true, '2026-12-18', '2026-12-19', $second);
    }

    /**
     * @test
     * @dataProvider endedStatuses
     */
    public function the_owner_is_free_as_soon_as_the_rental_ends_but_the_vehicle_keeps_its_days(string $ended)
    {
        $rental = $this->book('2026-12-08', '2026-12-10', ['status' => Rental::ONGOING]);
        $rental->extensions()->create([
            'previous_end_date' => '2026-12-10', 'new_end_date' => '2026-12-11',
            'days' => 1, 'unit_price' => 50000, 'amount' => 50000, 'respond_by' => now()->addHour(),
        ]);
        $second = $this->listing(['driver_id' => $this->listing->driver_id]);
        $availability = app(RentalAvailability::class);
        $days = fn (RentalListing $listing) => $availability->unavailableDays($listing, Carbon::parse('2026-12-01'));

        $this->assertFree(false, '2026-12-09', '2026-12-11', $second);
        $this->assertFree(false, '2026-12-11', '2026-12-11', $second);
        $this->assertTrue($availability->driverHasRental($rental->driver_id, today(), today()));

        $rental->update(['status' => $ended]);

        $this->assertFree(true, '2026-12-09', '2026-12-11', $second);
        $this->assertSame([], $days($second));
        $this->assertFalse($availability->driverHasRental($rental->driver_id, today(), today()));
        $this->assertTrue($availability->excludeDriversWithRental(Driver::query(), today(), today())->whereKey($rental->driver_id)->exists());
        $this->assertFree(false, '2026-12-09', '2026-12-10');
    }

    /**
     * @test
     * @dataProvider endedStatuses
     */
    public function the_database_accepts_a_rental_of_another_vehicle_once_the_first_has_ended(string $ended)
    {
        $this->book('2026-12-08', '2026-12-10', ['status' => $ended]);
        $second = $this->listing(['driver_id' => $this->listing->driver_id]);

        $this->assertTrue($this->book('2026-12-09', '2026-12-11', ['rental_listing_id' => $second->id])->exists);
    }

    public static function endedStatuses(): array
    {
        return ['terminée' => [Rental::FINISHED], 'clôturée' => [Rental::CLOSED]];
    }

    /** @test */
    public function blocked_days_are_not_free()
    {
        $this->listing->unavailabilities()->create(['start_date' => '2026-12-15', 'end_date' => '2026-12-16']);

        $this->assertFree(false, '2026-12-16', '2026-12-17');
        $this->assertFree(true, '2026-12-17', '2026-12-18');
    }

    /** @test */
    public function a_legacy_rental_blocks_its_dates_until_it_is_closed()
    {
        $order = $this->legacyRental('2026-12-15', '2026-12-25');
        $this->assertFree(false, '2026-12-25', '2026-12-26');
        $this->assertFree(true, '2026-12-26', '2026-12-27');
        // Une ancienne location n'est pas une course : elle n'occupe pas aujourd'hui
        $this->assertFree(true, '2026-12-09', '2026-12-10');

        $order->update(['status' => Order::CANCELLED]);
        $this->assertFree(true, '2026-12-20', '2026-12-21');

        $order->update(['status' => Order::DELIVERED_FINISH, 'is_completed' => true]);
        $this->assertFree(true, '2026-12-20', '2026-12-21');
    }

    /**
     * @test
     * @dataProvider rides
     */
    public function a_ride_occupies_its_window(string $type, string $confirmedAt, string $lastBusyDay)
    {
        $order = $this->order(['delivery_type_code' => $type, 'order_date' => $confirmedAt]);
        $after = Carbon::parse($lastBusyDay)->addDay()->toDateString();

        $this->assertFree(false, $lastBusyDay, $lastBusyDay);
        $this->assertFree(true, $after, $after);
        $this->assertSame($lastBusyDay, RentalAvailability::orderWindowEnd($type, Carbon::parse($confirmedAt))->toDateString());

        $order->update(['is_completed' => true]);
        $this->assertFree(true, $lastBusyDay, $lastBusyDay);
    }

    public static function rides(): array
    {
        return [
            'express' => [DeliveryType::TYPE_EXPRESS, '2026-12-09 09:30:00', '2026-12-09'],
            'en journée' => [DeliveryType::TYPE_EN_JOURNEE, '2026-12-09 08:00:00', '2026-12-09'],
            'de nuit' => [DeliveryType::TYPE_DE_NUIT, '2026-12-09 08:00:00', '2026-12-10'],
            'en semaine' => [DeliveryType::TYPE_DE_SEMAINE, '2026-12-08 08:00:00', '2026-12-12'],
            'en semaine, confirmée dimanche' => [DeliveryType::TYPE_DE_SEMAINE, '2026-12-06 08:00:00', '2026-12-12'],
            'en semaine, en retard' => [DeliveryType::TYPE_DE_SEMAINE, '2026-12-01 08:00:00', '2026-12-09'],
            'express, en retard' => [DeliveryType::TYPE_EXPRESS, '2026-12-01 08:00:00', '2026-12-09'],
        ];
    }

    /** @test */
    public function the_ride_of_another_driver_changes_nothing()
    {
        $this->order(['driver_id' => $this->rentalDriver()->id, 'delivery_type_code' => DeliveryType::TYPE_EXPRESS]);

        $this->assertFree(true, '2026-12-09', '2026-12-09');
    }

    /** @test */
    public function except_rental_id_ignores_the_rental_itself()
    {
        $rental = $this->book('2026-12-15', '2026-12-17');

        $free = fn (?int $except) => app(RentalAvailability::class)
            ->isFree($this->listing, Carbon::parse('2026-12-15'), Carbon::parse('2026-12-17'), $except);
        $this->assertFalse($free(null));
        $this->assertTrue($free($rental->id));
    }

    /** @test */
    public function drivers_with_a_rental_are_excluded_on_its_days_only()
    {
        $this->book('2026-12-15', '2026-12-17', ['blocked_until' => '2026-12-19']);
        $id = $this->listing->driver_id;
        $availability = app(RentalAvailability::class);

        foreach ([['2026-12-17', true], ['2026-12-15', true], ['2026-12-14', false], ['2026-12-18', false]] as [$day, $busy]) {
            $day = Carbon::parse($day);
            $this->assertSame($busy, $availability->driverHasRental($id, $day, $day));
            $this->assertSame(! $busy, $availability->excludeDriversWithRental(Driver::query(), $day, $day)->whereKey($id)->exists());
        }
    }

    /** @test */
    public function the_calendar_lists_the_busy_days_of_the_month()
    {
        $this->order(['delivery_type_code' => DeliveryType::TYPE_DE_NUIT]);
        $this->book('2026-12-15', '2026-12-16', ['blocked_until' => '2026-12-17']);
        $this->legacyRental('2026-12-20', '2026-12-21');
        $this->listing->unavailabilities()->create(['start_date' => '2026-12-30', 'end_date' => '2027-01-02']);
        $second = $this->listing(['driver_id' => $this->listing->driver_id]);
        $this->rental(Rental::CONFIRMED, ['rental_listing_id' => $second->id, 'start_date' => '2026-12-25', 'end_date' => '2026-12-25', 'blocked_until' => '2026-12-28']);

        $this->assertSame(
            ['2026-12-09', '2026-12-10', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-20', '2026-12-21', '2026-12-25', '2026-12-30', '2026-12-31'],
            app(RentalAvailability::class)->unavailableDays($this->listing, Carbon::parse('2026-12-01')),
        );
        $this->assertSame(['2027-01-01', '2027-01-02'],
            app(RentalAvailability::class)->unavailableDays($this->listing, Carbon::parse('2027-01-20')));
    }
}
