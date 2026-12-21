<?php

namespace Tests\Feature\Rentals;

use App\Models\DriverNotification;
use App\Models\Rental;
use App\Models\RentalPayout;
use App\Models\Transaction;
use App\Rentals\RentalPayouts;
use Carbon\Carbon;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

class RentalPayoutTest extends TestCase
{
    use CreatesRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-01-14 00:00:00');
    }

    private function payout(Rental $rental, array $attrs = []): RentalPayout
    {
        return $rental->payouts()->create($attrs + ['driver_id' => $rental->driver_id, 'amount' => 169000, 'due_at' => now()]);
    }

    /** @test */
    public function a_payout_is_credited_once()
    {
        $rental = $this->paidRental(Rental::FINISHED);
        $payout = $this->payout($rental);

        $this->assertTrue(app(RentalPayouts::class)->pay($payout->id));
        $this->assertFalse(app(RentalPayouts::class)->pay($payout->id));

        $this->assertEquals(169000, $rental->driver->fresh()->current_balance);
        $transaction = Transaction::sole();
        $this->assertSame([Transaction::TYPE_CREDIT, $rental->id], [$transaction->type, $transaction->rental_id]);
        $this->assertSame(RentalPayout::PAID, $payout->fresh()->status);
        $this->assertNotNull($payout->fresh()->paid_at);
        $this->assertSame(Rental::CLOSED, $rental->fresh()->status);
        $this->assertSame(1, DriverNotification::where(['driver_id' => $rental->driver_id, 'type' => 'rentals'])->count());
    }

    /** @test */
    public function the_share_of_a_cancelled_rental_leaves_it_cancelled()
    {
        $rental = $this->paidRental(Rental::CANCELLED);

        $this->assertTrue(app(RentalPayouts::class)->pay($this->payout($rental, ['amount' => 40000])->id));

        $this->assertSame(Rental::CANCELLED, $rental->fresh()->status);
        $this->assertEquals(40000, $rental->driver->fresh()->current_balance);
    }

    /** @test */
    public function held_cancelled_or_not_due_payouts_are_not_credited()
    {
        foreach ([['status' => RentalPayout::HELD], ['status' => RentalPayout::CANCELLED], ['due_at' => now()->addSecond()]] as $attrs) {
            $rental = $this->paidRental(Rental::FINISHED);
            $this->assertFalse(app(RentalPayouts::class)->pay($this->payout($rental, $attrs)->id));
            $this->assertEquals(0, $rental->driver->fresh()->current_balance);
        }
        $this->assertSame(0, Transaction::count());
    }
}
