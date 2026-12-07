<?php

namespace Tests\Feature\Rentals;

use App\Models\CustomerNotification;
use App\Models\DriverNotification;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Rental;
use App\Models\RentalPayout;
use App\Models\Setting;
use App\Models\Transaction;
use App\Rentals\Exceptions\RentalRefused;
use App\Rentals\RentalCancellation;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

/** Location du 10 au 12 janvier 2027 : 150 000 + 24 000 de livraison, commission 5 000. */
class RentalCancellationTest extends TestCase
{
    use CreatesRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-20 10:00:00');
        $this->openMarketplace();
        Setting::updateOrCreate(['name' => 'RENTAL_DRIVER_CANCEL_PENALTY'], ['value' => '5000']);
    }

    private function byCustomer(Rental $rental, array $data = []): TestResponse
    {
        return $this->actingAs($rental->customer, 'api-customers')
            ->putJson("/api/v1/rentals/{$rental->id}/cancel", $data + ['expected_refund' => $this->shownRefund($rental) ?? 0]);
    }

    /** Montant que l'app affiche avant de demander confirmation. */
    private function shownRefund(Rental $rental): ?int
    {
        return $this->actingAs($rental->customer, 'api-customers')->getJson("/api/v1/rentals/{$rental->id}")
            ->assertOk()->assertJsonStructure(['data' => ['cancellation_refund']])->json('data.cancellation_refund');
    }

    private function byDriver(Rental $rental, string $action = 'cancel', array $data = []): TestResponse
    {
        return $this->actingAs($rental->driver, 'api-drivers')->putJson("/api/v1/drivers/rentals/{$rental->id}/{$action}", $data);
    }

    /**
     * @test
     * @dataProvider cases
     */
    public function each_case_has_its_refund_driver_share_and_penalty(string $actor, string $status, string $at, int $refund, int $driver, int $penalty)
    {
        $rental = $status === Rental::PAYMENT_PENDING ? $this->rental($status) : $this->paidRental($status);
        Carbon::setTestNow($at);

        $response = match ($actor) {
            'customer' => $this->byCustomer($rental),
            'refuse' => $this->byDriver($rental, 'refuse'),
            'driver' => $this->byDriver($rental),
        };
        $response->assertOk()->assertJsonPath('data.status', 'CANCELLED');

        $rental->refresh();
        $this->assertSame([$refund, $actor === 'customer' ? 'customer' : 'driver'], [$rental->refund_amount, $rental->cancelled_by]);
        $this->assertSame($refund, (int) PaymentRefund::sum('amount'));
        $this->assertSame($driver, (int) RentalPayout::sum('amount'));
        $this->assertEquals(-$penalty, $rental->driver->fresh()->current_balance);
        $this->assertSame(Rental::CANCELLED, $rental->histories->last()->status);
    }

    public static function cases(): array
    {
        return [
            'client, non payée' => ['customer', Rental::PAYMENT_PENDING, '2026-12-20 10:00:00', 0, 0, 0],
            'client, avant la réponse' => ['customer', Rental::REQUESTED, '2027-01-09 10:00:00', 174000, 0, 0],
            'client, 48 h et 1 min avant' => ['customer', Rental::CONFIRMED, '2027-01-07 23:59:00', 174000, 0, 0],
            'client, 48 h avant' => ['customer', Rental::CONFIRMED, '2027-01-08 00:00:00', 129000, 40000, 0],
            'client, jour du début' => ['customer', Rental::CONFIRMED, '2027-01-10 23:59:00', 129000, 40000, 0],
            'client, lendemain, jamais livré' => ['customer', Rental::CONFIRMED, '2027-01-11 00:00:00', 174000, 0, 0],
            'client, jamais livré, après la fin' => ['customer', Rental::CONFIRMED, '2027-01-13 12:00:00', 174000, 0, 0],
            'chauffeur refuse' => ['refuse', Rental::REQUESTED, '2026-12-20 10:00:00', 174000, 0, 0],
            'chauffeur annule une demande' => ['driver', Rental::REQUESTED, '2026-12-20 10:00:00', 174000, 0, 0],
            'chauffeur annule' => ['driver', Rental::CONFIRMED, '2026-12-25 10:00:00', 174000, 0, 5000],
            'chauffeur annule après le premier jour' => ['driver', Rental::CONFIRMED, '2027-01-11 10:00:00', 174000, 0, 5000],
        ];
    }

    /** @test */
    public function a_refund_that_changed_since_it_was_shown_returns_409()
    {
        Carbon::setTestNow('2027-01-09 10:00:00');
        $rental = $this->paidRental(Rental::REQUESTED);
        $shown = $this->shownRefund($rental);
        $this->assertSame(174000, $shown);

        // Le chauffeur accepte pendant que le client confirme son annulation
        $rental->update(['status' => Rental::CONFIRMED]);
        $this->byCustomer($rental, ['expected_refund' => $shown])->assertStatus(409)
            ->assertJsonPath('data.cancellation_refund', 129000);
        $this->assertSame([Rental::CONFIRMED, null], [$rental->fresh()->status, $rental->fresh()->refund_amount]);
        $this->assertSame(0, PaymentRefund::count() + RentalPayout::count());

        $this->byCustomer($rental, ['expected_refund' => 129000])->assertOk();
        $this->assertSame(129000, (int) PaymentRefund::sole()->amount);
    }

    /** @test */
    public function the_customer_must_send_the_refund_shown()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);

        $this->byCustomer($rental, ['expected_refund' => null])->assertStatus(422);
        $this->assertSame(Rental::CONFIRMED, $rental->fresh()->status);
    }

    /** @test */
    public function no_refund_is_shown_once_the_rental_cannot_be_cancelled()
    {
        foreach ([Rental::ONGOING, Rental::FINISHED, Rental::CLOSED, Rental::CANCELLED] as $status) {
            $this->assertNull($this->shownRefund($this->paidRental($status)));
        }
    }

    /** @test */
    public function the_driver_share_is_never_negative()
    {
        $rental = $this->paidRental(Rental::CONFIRMED, ['rental_amount' => 10000, 'total_amount' => 34000]);
        Carbon::setTestNow('2027-01-09 10:00:00');

        $this->byCustomer($rental)->assertOk();

        $this->assertSame(31000, $rental->fresh()->refund_amount);
        $this->assertSame(0, RentalPayout::count());
    }

    /** @test */
    public function the_driver_share_is_due_24_hours_after_the_cancellation()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);
        Carbon::setTestNow('2027-01-09 10:00:00');
        $this->byCustomer($rental)->assertOk();

        $payout = RentalPayout::sole();
        $this->assertSame(['2027-01-10 10:00:00', RentalPayout::PENDING, $rental->driver_id],
            [$payout->due_at->toDateTimeString(), $payout->status, $payout->driver_id]);
        // Remboursement partiel : la facture reste payée
        $this->assertSame(Invoice::PAID, $rental->invoice->fresh()->status);
    }

    /** @test */
    public function a_driver_cancellation_debits_the_penalty_and_demotes_the_listing()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);
        $this->byDriver($rental, 'cancel', ['reason' => 'Panne moteur'])->assertOk();

        $transaction = Transaction::sole();
        $this->assertSame([Transaction::TYPE_DEBIT, $rental->id], [$transaction->type, $transaction->rental_id]);
        $this->assertEquals(5000, $transaction->amount);
        $this->assertSame('2027-01-19 10:00:00', $rental->listing->fresh()->demoted_until->toDateTimeString());
        $this->assertSame('Panne moteur', $rental->fresh()->cancel_reason);
        $this->assertSame(Invoice::REFUNDED, $rental->invoice->fresh()->status);
        $this->assertSame(1, CustomerNotification::where(['customer_id' => $rental->customer_id, 'type' => 'rentals'])->count());
    }

    /** @test */
    public function a_penalty_of_zero_creates_no_transaction()
    {
        Setting::updateOrCreate(['name' => 'RENTAL_DRIVER_CANCEL_PENALTY'], ['value' => '0']);
        $rental = $this->paidRental(Rental::CONFIRMED);

        $this->byDriver($rental)->assertOk();

        $this->assertSame(0, Transaction::count());
        $this->assertNotNull($rental->listing->fresh()->demoted_until);
    }

    /** @test */
    public function a_refusal_does_not_demote_the_listing()
    {
        $rental = $this->paidRental(Rental::REQUESTED);
        $this->byDriver($rental, 'refuse')->assertOk();

        $this->assertNull($rental->listing->fresh()->demoted_until);
        $this->byDriver($rental, 'refuse')->assertStatus(400);
        $this->byDriver($this->paidRental(Rental::CONFIRMED), 'refuse')->assertStatus(400)
            ->assertJsonPath('message', "Cette demande n'attend plus de réponse");
    }

    /** @test */
    public function cancelling_twice_has_one_effect()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);
        $stale = Rental::find($rental->id);
        $service = app(RentalCancellation::class);
        $service->cancel($rental, 'customer', $rental->customer_id, 'Chantier reporté');

        try {
            $service->cancel($stale, 'driver', $stale->driver_id, 'Panne');
            $this->fail('La seconde annulation devait être refusée');
        } catch (RentalRefused $e) {
            $this->assertSame('Cette réservation ne peut plus être annulée', $e->getMessage());
        }

        $this->assertSame(1, PaymentRefund::count());
        $this->assertSame(0, Transaction::count());
        $this->assertSame('customer', $rental->fresh()->cancelled_by);
    }

    /** @test */
    public function the_system_never_cancels_a_rental_that_has_moved_on()
    {
        $rental = $this->paidRental(Rental::REQUESTED);
        $stale = Rental::find($rental->id);
        $rental->update(['status' => Rental::CONFIRMED]);

        $this->expectException(RentalRefused::class);
        try {
            app(RentalCancellation::class)->cancel($stale, 'system', null, 'Sans réponse du chauffeur');
        } finally {
            $this->assertSame(Rental::CONFIRMED, $rental->fresh()->status);
        }
    }

    /** @test */
    public function cancel_after_delivery_points_to_support()
    {
        $rental = $this->paidRental(Rental::ONGOING);
        $message = 'Le véhicule est déjà livré : contactez le support';

        $this->byCustomer($rental)->assertStatus(400)->assertJsonPath('message', $message);
        $this->byDriver($rental)->assertStatus(400)->assertJsonPath('message', $message);
        $this->assertSame(Rental::ONGOING, $rental->fresh()->status);
    }

    /** @test */
    public function the_refund_never_exceeds_the_amount_collected()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);
        // PAYMENT_TEST_AMOUNT = 100
        Payment::whereKey($rental->payment_id)->update(['amount' => 100]);

        $this->byCustomer($rental)->assertOk();

        $this->assertSame(100, (int) PaymentRefund::sole()->amount);
        $this->assertSame(100, $rental->fresh()->refund_amount);
    }

    /** @test */
    public function cancelled_dates_can_be_booked_again()
    {
        $this->fakeGoogle(12);
        $listing = $this->listing();
        $dates = ['start_date' => '2027-01-10', 'end_date' => '2027-01-12'];
        $rental = $this->paidRental(Rental::CONFIRMED, ['rental_listing_id' => $listing->id]);
        $this->book($listing, $this->rentalCustomer(), $dates)->assertStatus(409);

        $this->byCustomer($rental)->assertOk();
        $this->book($listing, $this->rentalCustomer(), $dates)->assertOk();
    }

    /** @test */
    public function the_other_party_is_told_and_an_unpaid_request_stays_unknown_to_the_driver()
    {
        $this->byCustomer($this->rental(Rental::PAYMENT_PENDING))->assertOk();
        $this->assertSame(0, DriverNotification::count());

        $rental = $this->paidRental(Rental::REQUESTED);
        $this->byCustomer($rental)->assertOk();
        $this->assertSame([$rental->driver_id], DriverNotification::pluck('driver_id')->all());
    }

    /** @test */
    public function nobody_cancels_the_rental_of_someone_else()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);

        $this->actingAs($this->rentalCustomer(), 'api-customers')->putJson("/api/v1/rentals/{$rental->id}/cancel", ['expected_refund' => 174000])->assertNotFound();
        foreach (['cancel', 'refuse'] as $action) {
            $this->actingAs($this->rentalDriver(), 'api-drivers')->putJson("/api/v1/drivers/rentals/{$rental->id}/{$action}")->assertNotFound();
        }
    }
}
