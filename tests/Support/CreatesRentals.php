<?php

namespace Tests\Support;

use App\Models\Customer;
use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Models\Setting;
use App\Rentals\RentalPeriodBackfill;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Données des tests de location : annonce publiée à 50 000 XOF/jour, modèle à 1 000 XOF/km, départ à Abidjan.
 */
trait CreatesRentals
{
    private int $phoneSequence = 0;

    protected function rentalDriver(array $attrs = []): Driver
    {
        return Driver::factory()->create($attrs + [
            'phone' => $this->nextPhone('05'),
            'services' => ['location'],
            'current_balance' => 0,
            'old_balance' => 0,
        ]);
    }

    protected function rentalCustomer(array $attrs = []): Customer
    {
        return Customer::create($attrs + [
            'name' => 'Client Location',
            'phone' => $this->nextPhone('07'),
            'is_active' => true,
        ]);
    }

    protected function listing(array $attrs = []): RentalListing
    {
        if (! isset($attrs['driver_id'])) {
            $attrs['driver_id'] = $this->rentalDriver()->id;
        }

        return RentalListing::factory()->create($attrs)->fresh();
    }

    /** Réservation de 3 jours (150 000 + 24 000 de livraison), du 10 au 12 janvier 2027 par défaut. */
    protected function rental(string $status, array $attrs = []): Rental
    {
        $listing = isset($attrs['rental_listing_id'])
            ? RentalListing::findOrFail($attrs['rental_listing_id'])
            : $this->listing();

        $rental = Rental::factory()->create($attrs + [
            'rental_listing_id' => $listing->id,
            'engin_id' => $listing->engin_id,
            'driver_id' => $listing->driver_id,
            'customer_id' => $attrs['customer_id'] ?? $this->rentalCustomer()->id,
            'status' => $status,
            // Renseigné dès que la demande est transmise au chauffeur
            'respond_by' => $status === Rental::PAYMENT_PENDING ? null : now()->addHours(2),
        ]);
        // Comme une réservation de l'API : son échéancier à une période
        app(RentalPeriodBackfill::class)->syncFirstPeriod($rental->id);

        return $rental->fresh();
    }

    /** Réservation dont la facture est payée par un paiement opérateur réussi. */
    protected function paidRental(string $status, array $attrs = []): Rental
    {
        $rental = $this->rental($status, $attrs);

        $invoice = Invoice::create([
            'rental_id' => $rental->id,
            'order_source' => 'rentals',
            'customer_id' => $rental->customer_id,
            'reference' => 'RENTAL-'.$rental->reference,
            'subtotal' => $rental->rental_amount,
            'fees_delivery' => $rental->delivery_amount,
            'total' => $rental->total_amount,
            'status' => Invoice::PAID,
            'is_paid_by_customer' => true,
            'currency_code' => 'XOF',
            'driver_due' => $rental->driver_amount,
            'service_due' => $rental->commission_amount,
        ]);

        $payment = Payment::create([
            'invoice_id' => $invoice->id,
            'user_id' => $rental->customer_id,
            'payment_method_code' => 'wave',
            'payment_reference' => Payment::generateReference(),
            'amount' => $rental->total_amount,
            'currency_code' => 'XOF',
            'status' => Payment::STATUS_SUCCESSFUL,
            'is_waiting' => false,
            'is_completed' => true,
            'provider' => 'fake',
            'payment_gateway_buyer_reference' => '+2250700000001',
            'payment_gateway_payment_method' => 'wave',
        ]);

        $rental->update(['payment_id' => $payment->id]);
        app(RentalPeriodBackfill::class)->syncFirstPeriod($rental->id);

        return $rental->fresh();
    }

    /** Google répond la même distance pour chaque départ demandé, et la même localité partout. */
    protected function fakeGoogle(float $km = 12.0, string $city = 'Abidjan'): void
    {
        Http::fake([
            'maps.googleapis.com/maps/api/distancematrix/*' => function ($request) use ($km) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

                return Http::response([
                    'status' => 'OK',
                    'rows' => array_map(fn () => ['elements' => [[
                        'status' => 'OK',
                        'distance' => ['value' => (int) round($km * 1000)],
                    ]]], explode('|', $query['origins'])),
                ]);
            },
            'maps.googleapis.com/maps/api/geocode/*' => Http::response([
                'status' => 'OK',
                'results' => [['address_components' => [['long_name' => $city, 'types' => ['locality', 'political']]]]],
            ]),
        ]);
    }

    /** Ouvre le parcours aux clients, avec l'opérateur de paiement de test (plafond 2 000 000 XOF). */
    protected function openMarketplace(): FakePaymentGateway
    {
        foreach (['RENTAL_MARKETPLACE_ENABLED' => '1', 'LOCATION_COMMISSION_OUEGO' => '5000'] as $name => $value) {
            Setting::updateOrCreate(['name' => $name], ['value' => $value]);
        }

        return FakePaymentGateway::install();
    }

    /** Réserve par l'API du 15 au 17 décembre 2026, créneau de jour : 174 000 XOF avec fakeGoogle(12). */
    protected function book(RentalListing $listing, Customer $customer, array $data = []): TestResponse
    {
        return $this->actingAs($customer, 'api-customers')->postJson('/api/v1/rentals', $data + [
            'rental_listing_id' => $listing->id,
            'start_date' => '2026-12-15',
            'end_date' => '2026-12-17',
            'shift' => 'day',
            'start_time' => ($data['shift'] ?? 'day') === 'night' ? '20:00' : '07:00',
            'site_address' => 'Cocody, Abidjan',
            'latitude' => 5.36,
            'longitude' => -3.98,
            'accept_conditions' => true,
            'expected_total' => 174000,
            'listing_revision' => $listing->fresh()->revision,
        ]);
    }

    private function nextPhone(string $prefix): string
    {
        return '225'.$prefix.str_pad((string) ++$this->phoneSequence, 8, '0', STR_PAD_LEFT);
    }
}
