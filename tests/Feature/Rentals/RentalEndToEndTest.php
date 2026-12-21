<?php

namespace Tests\Feature\Rentals;

use App\Jobs\ProcessRefund;
use App\Jobs\SendSms;
use App\Models\Engin;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\RentalPayout;
use App\Models\Transaction;
use App\Models\TypeEnginModel;
use App\Payments\Data\GatewayPaymentStatus;
use App\Rentals\SafetyChecklist;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesRentals;
use Tests\Support\DrivesLongRentals;
use Tests\TestCase;

/** Tout le parcours, par HTTP et commandes seulement. */
class RentalEndToEndTest extends TestCase
{
    use CreatesRentals;
    use DrivesLongRentals;

    /** @test */
    public function from_listing_to_payout()
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        $gateway = $this->openMarketplace();
        $this->fakeGoogle(12);
        TypeEnginModel::create(['type_engin_slug' => 'camion-benne', 'title' => '6 roues', 'slug' => '6-roues', 'transport_km_price' => 1000]);
        $driver = $this->rentalDriver();
        $customer = $this->rentalCustomer();
        $asDriver = fn () => $this->actingAs($driver, 'api-drivers');
        $asCustomer = fn () => $this->actingAs($customer, 'api-customers');
        $photos = fn (string ...$names) => array_map(fn ($n) => "https://files.ouego.test/{$n}.jpg", $names);

        // Le chauffeur enregistre son véhicule et publie son annonce
        $asDriver()->postJson('/api/v1/drivers/cars/create', [
            'type_engin_model_slug' => '6-roues', 'immatriculation' => '1234AB01', 'numero_carte_grise' => 'CG-1', 'brand' => 'Renault',
            'date_mise_en_production' => '2020', 'car_docs' => ['https://files.ouego.test/cg.pdf'],
            'safety_checklist' => array_fill_keys(array_keys(SafetyChecklist::ITEMS), true),
        ])->assertOk();
        $car = Engin::where('driver_id', (string) $driver->id)->sole();
        $this->assertSame('6-roues', $car->type_engin_model_slug);

        $listingId = $asDriver()->postJson('/api/v1/drivers/rental-listings', [
            'engin_id' => $car->id, 'day_price' => 50000, 'condition' => 'good', 'payload_tonnes' => 10, 'bucket_volume_m3' => 8,
            'departure_address' => 'Koumassi', 'departure_latitude' => 5.30, 'departure_longitude' => -4.00, 'max_distance_km' => 50,
            'conditions' => ['fuel' => 'customer', 'usage_zone' => 'city'],
            'photos' => array_map(fn ($p) => ['url' => "https://files.ouego.test/{$p}.jpg", 'position' => $p], ['front', 'back', 'side', 'bucket']),
        ])->assertOk()->json('data.id');
        $asDriver()->putJson("/api/v1/drivers/rental-listings/{$listingId}/submit")->assertOk();

        $need = 'type_engin=camion-benne&start_date=2026-12-15&end_date=2026-12-17&shift=day&latitude=5.36&longitude=-3.98';
        $asCustomer()->getJson("/api/v1/rental-listings/search?{$need}")->assertOk()->assertJsonCount(0, 'data.items');

        // Décision du dashboard : un seul UPDATE conditionné
        $published = DB::table('rental_listings')->where(['id' => $listingId, 'status' => 'PENDING_REVIEW', 'revision' => 1])
            ->update(['status' => 'PUBLISHED', 'reviewed_by' => 1, 'reviewed_at' => now(), 'decision_notified_at' => null]);
        $this->assertSame(1, $published);

        // Le client cherche, réserve et paie
        $asCustomer()->getJson("/api/v1/rental-listings/search?{$need}")->assertOk()
            ->assertJsonPath('data.items.0.id', $listingId)->assertJsonPath('data.items.0.total_amount', 174000);
        $rentalId = $this->book(RentalListing::find($listingId), $customer)->assertOk()->json('data.id');
        $payment = Payment::findOrFail($asCustomer()->putJson("/api/v1/rentals/{$rentalId}/pay", ['payment_method' => 'wave'])->assertOk()->json('data.id'));
        $gateway->willReturnStatus(new GatewayPaymentStatus(GatewayPaymentStatus::SUCCESSFUL, 174000, '+2250700000001', 'wave'));
        $this->postJson('/api/v1/payments/webhook/fake', [
            'provider_payment_id' => $payment->provider_payment_id, 'reference' => $payment->payment_reference,
        ], ['X-Fake-Signature' => 'ok'])->assertSuccessful();
        $asCustomer()->getJson("/api/v1/rentals/{$rentalId}")->assertJsonPath('data.status', 'REQUESTED');

        // Le chauffeur accepte, livre et rend
        $asDriver()->putJson("/api/v1/drivers/rentals/{$rentalId}/accept")->assertOk();
        Carbon::setTestNow('2026-12-15 07:00:00');
        $asDriver()->putJson("/api/v1/drivers/rentals/{$rentalId}/deliver", ['photos' => $photos('a', 'b', 'c', 'd')])->assertOk();
        $asCustomer()->putJson("/api/v1/rentals/{$rentalId}/confirm-reception")->assertOk();
        Carbon::setTestNow('2026-12-17 18:00:00');
        $asDriver()->putJson("/api/v1/drivers/rentals/{$rentalId}/return", ['photos' => $photos('e')])->assertOk();

        // Versement 24 h après la fin des dates
        Carbon::setTestNow('2026-12-18 23:59:00');
        $this->artisan('rentals:process')->assertSuccessful();
        $this->assertEquals(0, $driver->fresh()->current_balance);

        Carbon::setTestNow('2026-12-19 00:00:00');
        $this->artisan('rentals:process')->assertSuccessful();
        $this->artisan('rentals:process')->assertSuccessful();
        $this->assertEquals(169000, $driver->fresh()->current_balance);
        $this->assertSame($rentalId, Transaction::sole()->rental_id);
        $asCustomer()->getJson("/api/v1/rentals/{$rentalId}")->assertJsonPath('data.status', 'CLOSED');
    }

    /** @test */
    public function long_rental_end_to_end()
    {
        Bus::fake([SendSms::class, ProcessRefund::class]);
        $rental = $this->deliveredLongRental();

        $this->processAt('2026-12-21 10:00:00');
        $this->confirmPayment($this->payPeriod($rental, 2));
        $this->processAt('2026-12-28 10:00:00');
        $this->confirmPayment($this->payPeriod($rental, 3));
        Carbon::setTestNow('2026-12-31 18:00:00');
        $this->returnVehicle($rental)->assertOk();
        $this->actingAs($rental->customer, 'api-customers')->putJson("/api/v1/rentals/{$rental->id}/confirm-reception")->assertOk();
        $this->processAt('2027-01-02 10:00:00');

        $this->assertSame([369000, 350000, 150000], RentalPayout::orderBy('sequence')->pluck('amount')->all());
        $this->assertSame([RentalPayout::PAID], RentalPayout::distinct()->pluck('status')->all());
        $this->assertSame(Rental::CLOSED, $rental->fresh()->status);
        $this->assertEquals(869000, $rental->driver->fresh()->current_balance);
    }
}
