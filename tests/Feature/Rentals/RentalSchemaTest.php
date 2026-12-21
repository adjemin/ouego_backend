<?php

namespace Tests\Feature\Rentals;

use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\Transaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/**
 * Dernier rempart contre la double réservation : les contraintes d'exclusion de la base.
 */
class RentalSchemaTest extends TestCase
{
    use CreatesRentals;

    private function book(RentalListing $listing, string $start, string $end, array $attrs = []): Rental
    {
        return $this->rental($attrs['status'] ?? Rental::CONFIRMED, $attrs + [
            'rental_listing_id' => $listing->id,
            'start_date' => $start,
            'end_date' => $end,
            'blocked_until' => $end,
        ]);
    }

    private function assertOverlapRefused(callable $booking): void
    {
        try {
            // Point de sauvegarde : l'erreur SQL n'interrompt pas la transaction du test
            DB::transaction($booking);
        } catch (QueryException $e) {
            $this->assertSame('23P01', $e->getCode());

            return;
        }

        $this->fail('La base a accepté deux réservations qui se croisent');
    }

    /** @test */
    public function same_vehicle_cannot_have_overlapping_active_rentals()
    {
        $listing = $this->listing();
        $this->book($listing, '2027-01-10', '2027-01-12');

        // Autre chauffeur sur la ligne : seule la contrainte du véhicule peut refuser
        $other = $this->rentalDriver();
        $this->assertOverlapRefused(fn () => $this->book($listing, '2027-01-12', '2027-01-14', ['driver_id' => $other->id]));
    }

    /** @test */
    public function turnaround_days_block_the_vehicle()
    {
        $listing = $this->listing();
        $this->book($listing, '2027-01-10', '2027-01-12', ['blocked_until' => '2027-01-14']);

        $this->assertOverlapRefused(fn () => $this->book($listing, '2027-01-14', '2027-01-15'));
        $this->assertTrue($this->book($listing, '2027-01-15', '2027-01-16')->exists);
    }

    /** @test */
    public function same_driver_cannot_have_two_rentals_on_the_same_day()
    {
        $first = $this->listing();
        $second = $this->listing(['driver_id' => $first->driver_id]);
        $this->book($first, '2027-01-10', '2027-01-12');

        $this->assertOverlapRefused(fn () => $this->book($second, '2027-01-12', '2027-01-13'));
    }

    /** @test */
    public function driver_can_rent_another_vehicle_during_turnaround()
    {
        $first = $this->listing();
        $second = $this->listing(['driver_id' => $first->driver_id]);
        $this->book($first, '2027-01-10', '2027-01-12', ['blocked_until' => '2027-01-14']);

        $this->assertTrue($this->book($second, '2027-01-13', '2027-01-14')->exists);
    }

    /** @test */
    public function cancelled_rental_frees_the_dates()
    {
        $listing = $this->listing();
        $this->book($listing, '2027-01-10', '2027-01-12', ['status' => Rental::CANCELLED]);

        $this->assertTrue($this->book($listing, '2027-01-10', '2027-01-12')->exists);
    }

    /** @test */
    public function ends_at_depends_on_the_shift()
    {
        $endsAt = fn (string $shift) => (new Rental(['end_date' => '2027-01-12', 'shift' => $shift]))->endsAt()->toDateTimeString();

        $this->assertSame('2027-01-13 00:00:00', $endsAt(Rental::SHIFT_DAY));
        $this->assertSame('2027-01-13 07:00:00', $endsAt(Rental::SHIFT_NIGHT));
        $this->assertSame('2027-01-13 07:00:00', $endsAt(Rental::SHIFT_DOUBLE));
    }

    /** @test */
    public function a_draft_can_be_almost_empty()
    {
        $listing = $this->listing();
        $draft = RentalListing::create(['engin_id' => $listing->engin_id + 1000, 'driver_id' => $listing->driver_id])->fresh();

        $this->assertSame(RentalListing::DRAFT, $draft->status);
        $this->assertNull($draft->day_price);
        $this->assertSame(1, $draft->revision);
    }

    /** @test */
    public function wallet_movements_can_be_linked_to_a_rental()
    {
        $rental = $this->rental(Rental::FINISHED);
        $driver = $rental->driver;

        $driver->creditBalance(169000, null, $rental->id);
        $driver->debitBalance(5000, null, $rental->id);

        $this->assertEquals(164000, $driver->fresh()->current_balance);
        $this->assertSame(2, Transaction::where('rental_id', $rental->id)->whereNull('order_id')->count());
    }

    /** @test */
    public function a_status_change_is_recorded()
    {
        $rental = $this->rental(Rental::CANCELLED);
        $rental->recordHistory(Rental::CANCELLED, 'customer', 7, 'Chantier reporté');

        $this->assertDatabaseHas('rental_histories', [
            'rental_id' => $rental->id, 'status' => 'CANCELLED', 'actor' => 'customer', 'actor_id' => 7, 'reason' => 'Chantier reporté',
        ]);
    }
}
