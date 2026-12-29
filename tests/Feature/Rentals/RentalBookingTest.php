<?php

namespace Tests\Feature\Rentals;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesRentals;
use Tests\Support\FakePaymentGateway;
use Tests\TestCase;

class RentalBookingTest extends TestCase
{
    use CreatesRentals;

    private FakePaymentGateway $gateway;

    private Customer $customer;

    private RentalListing $listing;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->gateway = $this->openMarketplace();
        $this->customer = $this->rentalCustomer();
        $this->listing = $this->listing(['turnaround_days' => 2]);
    }

    /** @test */
    public function a_customer_books_a_vehicle()
    {
        $this->fakeGoogle(12);

        $id = $this->book($this->listing, $this->customer, ['total_amount' => 1, 'unit_price' => 1])->assertOk()
            ->assertJsonPath('data.status', 'PAYMENT_PENDING')
            ->assertJsonPath('data.total_amount', 174000)
            ->json('data.id');

        $rental = Rental::findOrFail($id);
        $this->assertSame([174000, 5000, 169000, 50000], [$rental->total_amount, $rental->commission_amount, $rental->driver_amount, $rental->unit_price]);
        $this->assertSame('2026-12-19', $rental->blocked_until->toDateString());
        $this->assertSame('2026-12-09 10:30:00', $rental->payment_expires_at->toDateTimeString());
        $this->assertSame($this->listing->conditions, $rental->conditions_snapshot);
        $this->assertSame($this->customer->id, $rental->customer_id);
        $this->assertSame([Rental::PAYMENT_PENDING], $rental->histories->pluck('status')->all());

        $invoice = $rental->invoice;
        $this->assertSame(['rentals', null, Invoice::UNPAID], [$invoice->order_source, $invoice->order_id, $invoice->status]);
        $this->assertEquals([174000, 169000, 5000], [$invoice->total, $invoice->driver_due, $invoice->service_due]);
    }

    /** @test */
    public function later_changes_do_not_alter_the_rental()
    {
        $this->fakeGoogle(12);
        $rental = Rental::findOrFail($this->book($this->listing, $this->customer)->json('data.id'));
        $before = $rental->getAttributes();

        $this->listing->update(['day_price' => 90000, 'conditions' => ['fuel' => 'included'], 'turnaround_days' => 5]);
        Setting::updateOrCreate(['name' => 'LOCATION_COMMISSION_OUEGO'], ['value' => '9000']);

        $this->assertSame($before, $rental->fresh()->getAttributes());
    }

    /** @test */
    public function a_different_expected_total_returns_409()
    {
        $this->fakeGoogle(12);

        $this->book($this->listing, $this->customer, ['expected_total' => 170000])
            ->assertStatus(409)->assertJsonPath('data.total_amount', 174000);
        $this->assertSame(0, Rental::count());
    }

    /** @test */
    public function conditions_changed_since_the_page_was_opened_return_409()
    {
        $this->fakeGoogle(12);
        $seen = $this->listing->revision;
        $this->actingAs($this->listing->driver, 'api-drivers')->putJson("/api/v1/drivers/rental-listings/{$this->listing->id}", [
            'conditions' => ['deposit_amount' => 500000] + $this->listing->conditions,
        ])->assertOk()->assertJsonPath('data.status', RentalListing::PUBLISHED);

        // Même prix : seule la version de l'annonce trahit le changement
        $this->book($this->listing, $this->customer, ['listing_revision' => $seen])->assertStatus(409)
            ->assertJsonPath('message', "L'annonce vient d'être modifiée, ouvrez-la à nouveau");
        $this->assertSame(0, Rental::count());

        $this->book($this->listing, $this->customer)->assertOk()->assertJsonPath('data.conditions.deposit_amount', 500000);
    }

    /**
     * @test
     * @dataProvider invalidInput
     */
    public function invalid_bookings_are_rejected(array $data)
    {
        $this->fakeGoogle(12);

        $this->book($this->listing, $this->customer, $data)->assertStatus(422);
        $this->assertSame(0, Rental::count());
    }

    public static function invalidInput(): array
    {
        return [
            'conditions non acceptées' => [['accept_conditions' => false]],
            'date passée' => [['start_date' => '2026-12-08', 'end_date' => '2026-12-09']],
            'sans adresse' => [['site_address' => '']],
            'sans heure d\'ouverture' => [['start_time' => null]],
            'heure mal écrite' => [['start_time' => '7h']],
            'jour, trop tôt' => [['start_time' => '04:59']],
            'jour, trop tard' => [['start_time' => '14:01']],
            'nuit, en journée' => [['shift' => 'night', 'start_time' => '08:00']],
            'heure déjà passée aujourd\'hui' => [['start_date' => '2026-12-09', 'end_date' => '2026-12-11', 'start_time' => '09:00']],
            'sans total affiché' => [['expected_total' => null]],
            'sans version affichée' => [['listing_revision' => null]],
        ];
    }

    /**
     * @test
     * @testWith ["day", "07:30", "15:30", 8, 174000]
     *           ["night", "20:00", "04:00", 8, 114000]
     *           ["double", "06:00", "22:00", 16, 264000]
     */
    public function the_customer_chooses_when_the_day_starts(string $shift, string $start, string $end, int $hours, int $total)
    {
        $this->fakeGoogle(12);
        $listing = $this->listing(['night_price' => 30000]);

        $id = $this->book($listing, $this->customer, ['shift' => $shift, 'start_time' => $start, 'expected_total' => $total])->assertOk()
            ->assertJsonPath('data.start_time', $start)
            ->assertJsonPath('data.end_time', $end)
            ->assertJsonPath('data.hours_per_day', $hours)->json('data.id');
        $this->assertSame($start, Rental::find($id)->start_time);
    }

    /**
     * @test
     * @testWith ["night", "20:00", 174000]
     *           ["double", "06:00", 324000]
     */
    public function a_vehicle_without_a_night_price_cannot_be_booked_at_night(string $shift, string $start, int $total)
    {
        $this->fakeGoogle(12);

        $this->book($this->listing, $this->customer, ['shift' => $shift, 'start_time' => $start, 'expected_total' => $total])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Ce véhicule ne se loue que de jour');
        $this->assertSame(0, Rental::count());
    }

    /** @test */
    public function the_contract_pdf_is_frozen_with_the_accepted_conditions()
    {
        $this->fakeGoogle(12);
        $url = 'https://files.ouego.test/contrat.pdf';
        $listing = $this->listing(['conditions' => ['fuel' => 'customer', 'usage_zone' => 'city', 'document_url' => $url, 'late_fee_per_day' => 10000]]);

        $conditions = $this->book($listing, $this->customer)->assertOk()->json('data.conditions');

        $this->assertEquals(['fuel' => 'customer', 'usage_zone' => 'city', 'document_url' => $url], $conditions);
    }

    /** @test */
    public function driver_expenses_must_be_accepted_out_of_the_city()
    {
        $this->fakeGoogle(12, 'Yamoussoukro');
        Setting::updateOrCreate(['name' => 'RENTAL_DRIVER_EXPENSES_PER_DAY'], ['value' => '10000']);
        $site = ['latitude' => 5.30 + 40 / 110.6, 'longitude' => -4.00];

        $this->book($this->listing, $this->customer, $site)->assertStatus(400)
            ->assertJsonPath('message', 'Vous devez accepter de payer la nourriture et le logement du chauffeur');
        $id = $this->book($this->listing, $this->customer, $site + ['accept_driver_expenses' => true])->assertOk()->json('data.id');

        $rental = Rental::find($id);
        $this->assertSame([true, 10000, 'Yamoussoukro'], [$rental->is_out_of_city, $rental->driver_expenses_per_day, $rental->site_city]);
    }

    /** @test */
    public function a_listing_without_a_max_distance_can_be_booked_far_away()
    {
        $this->fakeGoogle(12);
        $far = ['latitude' => 6.82, 'longitude' => -5.27];

        $this->book($this->listing(['max_distance_km' => 50]), $this->customer, $far)->assertStatus(400);
        $this->book($this->listing(['max_distance_km' => null]), $this->customer, $far)->assertOk();
    }

    /** @test */
    public function the_listing_limits_are_enforced()
    {
        $this->fakeGoogle(12);

        $this->book($this->listing(['min_days' => 4]), $this->customer)->assertStatus(400);
        $this->book($this->listing(['max_days' => 2]), $this->customer)->assertStatus(400);
        $this->book($this->listing(['max_distance_km' => 2]), $this->customer)->assertStatus(400);
        $this->book($this->listing(['status' => RentalListing::SUSPENDED]), $this->customer)->assertNotFound();
        $this->assertSame(0, Rental::count());
    }

    /** @test */
    public function a_customer_has_at_most_three_pending_requests()
    {
        $this->fakeGoogle(12);
        $this->rental(Rental::PAYMENT_PENDING, ['customer_id' => $this->customer->id]);
        $this->rental(Rental::REQUESTED, ['customer_id' => $this->customer->id]);
        $this->rental(Rental::CONFIRMED, ['customer_id' => $this->customer->id]);

        $this->book($this->listing, $this->customer)->assertOk();
        $this->book($this->listing(), $this->customer)->assertStatus(400)
            ->assertJsonPath('message', 'Vous avez déjà 3 demandes en attente');
    }

    /** @test */
    public function a_driver_cannot_book_his_own_vehicle()
    {
        $this->fakeGoogle(12);
        $listing = $this->listing(['driver_id' => $this->rentalDriver(['phone' => '0700000901'])->id]);

        $this->book($listing, $this->rentalCustomer(['phone' => '+225 07 00 00 09 01']))->assertStatus(400)
            ->assertJsonPath('message', 'Vous ne pouvez pas réserver votre propre véhicule');
    }

    /** @test */
    public function taken_dates_return_409()
    {
        $this->fakeGoogle(12);
        $this->rental(Rental::REQUESTED, ['rental_listing_id' => $this->listing->id, 'start_date' => '2026-12-17', 'end_date' => '2026-12-18']);

        $this->book($this->listing, $this->customer)->assertStatus(409)
            ->assertJsonPath('message', "Ce véhicule n'est plus disponible à ces dates");
    }

    /** @test */
    public function a_total_above_the_operator_limit_is_refused()
    {
        $this->fakeGoogle(12);
        $this->gateway->maxAmount = 173999;

        $this->book($this->listing, $this->customer)->assertStatus(400);
        $this->gateway->configured = false;
        $this->book($this->listing, $this->customer)->assertStatus(503);
        $this->assertSame(0, Rental::count());
    }

    /** @test */
    public function booking_is_impossible_without_a_road_distance()
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->book($this->listing, $this->customer)->assertStatus(503);
        $this->assertSame(0, Rental::count());
    }

    /** @test */
    public function a_listing_edited_while_the_price_was_computed_is_refused()
    {
        $listing = $this->listing;
        // Le point de départ change pendant l'appel à Google : la distance calculée n'est plus la bonne
        Http::fake(function () use ($listing) {
            RentalListing::whereKey($listing->id)->update(['departure_latitude' => 5.5, 'revision' => 2]);

            return Http::response(['status' => 'OK', 'rows' => [['elements' => [['status' => 'OK', 'distance' => ['value' => 12000]]]]]]);
        });

        $this->book($listing, $this->customer)->assertStatus(409);
        $this->assertSame(0, Rental::count());
    }

    /** @test */
    public function nothing_can_be_booked_while_the_marketplace_is_closed()
    {
        $this->fakeGoogle(12);
        Setting::updateOrCreate(['name' => 'RENTAL_MARKETPLACE_ENABLED'], ['value' => '0']);

        $this->book($this->listing, $this->customer)->assertForbidden();
    }
}
