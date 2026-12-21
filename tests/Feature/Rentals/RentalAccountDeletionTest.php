<?php

namespace Tests\Feature\Rentals;

use App\Models\Rental;
use App\Models\RentalPayout;
use Tests\Support\CreatesRentals;
use Tests\TestCase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

class RentalAccountDeletionTest extends TestCase
{
    use CreatesRentals;

    private function deleteDriver(Rental $rental)
    {
        return $this->withToken(JWTAuth::fromUser($rental->driver))->deleteJson('/api/v1/drivers/account');
    }

    private function deleteCustomer(Rental $rental)
    {
        return $this->withToken(JWTAuth::fromUser($rental->customer))->deleteJson('/api/v1/customers/account');
    }

    /** @test */
    public function an_account_with_a_rental_in_progress_is_kept()
    {
        foreach (Rental::IN_PROGRESS as $status) {
            $rental = $this->rental($status);
            $this->actingAs($rental->driver, 'api-drivers')->deleteJson('/api/v1/drivers/account')->assertStatus(400)
                ->assertJsonPath('message', 'Vous avez une location en cours, vous ne pouvez pas supprimer votre compte');
            $this->actingAs($rental->customer, 'api-customers')->deleteJson('/api/v1/customers/account')->assertStatus(400)
                ->assertJsonPath('message', 'Vous avez une location en cours, vous ne pouvez pas supprimer votre compte');
        }
    }

    /** @test */
    public function a_driver_waiting_for_a_payout_is_kept()
    {
        $rental = $this->rental(Rental::FINISHED);
        $payout = $rental->payouts()->create(['driver_id' => $rental->driver_id, 'amount' => 1000, 'due_at' => now()]);

        $this->deleteDriver($rental)->assertStatus(400);
        $payout->update(['status' => RentalPayout::HELD]);
        $this->app['auth']->forgetGuards();
        $this->deleteDriver($rental)->assertStatus(400);

        $payout->update(['status' => RentalPayout::PAID]);
        $this->app['auth']->forgetGuards();
        $this->deleteDriver($rental)->assertOk();
    }

    /** @test */
    public function a_customer_without_rental_in_progress_can_leave()
    {
        $this->deleteCustomer($this->rental(Rental::CLOSED))->assertOk();
    }
}
