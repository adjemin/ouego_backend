<?php

namespace Tests\Feature\Rentals;

use App\Models\Rental;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

class RentalPrivacyTest extends TestCase
{
    use CreatesRentals;

    private function asCustomer(Rental $rental, string $path = ''): string
    {
        return $this->actingAs($rental->customer, 'api-customers')->getJson('/api/v1/rentals'.$path)->assertOk()->getContent();
    }

    private function asDriver(Rental $rental, string $path = ''): string
    {
        return $this->actingAs($rental->driver, 'api-drivers')->getJson('/api/v1/drivers/rentals'.$path)->assertOk()->getContent();
    }

    /** @test */
    public function phone_numbers_are_exchanged_at_confirmation()
    {
        $rental = $this->paidRental(Rental::REQUESTED);
        [$driverPhone, $customerPhone] = [$rental->driver->phone, $rental->customer->phone];

        foreach (['', "/{$rental->id}"] as $path) {
            $this->assertStringNotContainsString($driverPhone, $this->asCustomer($rental, $path));
            $this->assertStringNotContainsString($customerPhone, $this->asDriver($rental, $path));
        }

        $rental->update(['status' => Rental::CONFIRMED, 'confirmed_at' => now()]);
        $this->assertStringContainsString($driverPhone, $this->asCustomer($rental, "/{$rental->id}"));
        $this->assertStringContainsString($customerPhone, $this->asDriver($rental, "/{$rental->id}"));

        $rental->update(['status' => Rental::CANCELLED]);
        $this->assertStringNotContainsString($driverPhone, $this->asCustomer($rental, "/{$rental->id}"));
        $this->assertStringNotContainsString($customerPhone, $this->asDriver($rental, "/{$rental->id}"));
    }

    /** @test */
    public function the_designated_driver_is_shown_to_the_customer()
    {
        $rental = $this->paidRental(Rental::CONFIRMED, ['designated_driver_name' => 'Koffi Yao', 'designated_driver_phone' => '+2250708091011']);

        $this->actingAs($rental->customer, 'api-customers')->getJson("/api/v1/rentals/{$rental->id}")->assertOk()
            ->assertJsonPath('data.driver.name', 'Koffi Yao')
            ->assertJsonPath('data.driver.phone', '+2250708091011');
    }

    /** @test */
    public function the_registration_document_and_the_shares_stay_private()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);
        $body = $this->asCustomer($rental, "/{$rental->id}");

        foreach ([$rental->engin->numero_carte_grise, 'carte-grise.pdf', 'commission', 'driver_amount'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
    }

    /** @test */
    public function everyone_sees_only_their_own_rentals()
    {
        $rental = $this->paidRental(Rental::CONFIRMED);
        $other = $this->paidRental(Rental::CONFIRMED);

        $this->assertSame([$rental->id], array_column(json_decode($this->asCustomer($rental), true)['data']['items'], 'id'));
        $this->assertSame([$rental->id], array_column(json_decode($this->asDriver($rental), true)['data']['items'], 'id'));
        $this->actingAs($rental->customer, 'api-customers')->getJson("/api/v1/rentals/{$other->id}")->assertNotFound();
        $this->actingAs($rental->driver, 'api-drivers')->getJson("/api/v1/drivers/rentals/{$other->id}")->assertNotFound();
    }

    /** @test */
    public function the_driver_only_sees_requests_that_were_paid()
    {
        $rental = $this->rental(Rental::PAYMENT_PENDING);

        $this->assertSame([], json_decode($this->asDriver($rental), true)['data']['items']);
        $this->getJson("/api/v1/drivers/rentals/{$rental->id}")->assertNotFound();
    }
}
