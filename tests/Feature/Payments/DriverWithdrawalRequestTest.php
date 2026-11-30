<?php

namespace Tests\Feature\Payments;

use App\Models\Driver;
use App\Models\DriverWithdrawal;
use App\Models\Setting;
use App\Models\Transaction;
use App\Payments\Exceptions\PaymentRefused;
use App\Payments\WithdrawalService;
use Illuminate\Support\Facades\Event;
use Tests\Support\FakePaymentGateway;
use Tests\TestCase;

class DriverWithdrawalRequestTest extends TestCase
{
    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        FakePaymentGateway::install();
        $this->setting('WITHDRAWAL_FEE_PERCENT', '1');

        $this->driver = Driver::factory()->create(['current_balance' => 10000, 'old_balance' => 10000]);
    }

    private function setting(string $name, string $value): void
    {
        Setting::updateValue($name, $value);
        Setting::flushCache();
    }

    private function withdraw(array $data, ?Driver $driver = null)
    {
        return $this->actingAs($driver ?? $this->driver, 'api-drivers')
            ->postJson('/api/v1/drivers/transactions/balance/withdraw', $data);
    }

    private function valid(array $override = []): array
    {
        return array_merge(['amount' => 5000, 'payment_method' => 'wave', 'phone' => '07 00 00 00 01'], $override);
    }

    /** @test */
    public function a_request_debits_the_balance_and_creates_a_requested_withdrawal()
    {
        $this->withdraw($this->valid())
            ->assertOk()
            ->assertJsonPath('data.status', 'REQUESTED')
            ->assertJsonPath('data.fee_amount', 50)
            ->assertJsonPath('data.net_amount', 4950)
            ->assertJsonPath('data.recipient_phone', '+2250700000001');

        $w = DriverWithdrawal::sole();
        $this->assertStringStartsWith('WD-', $w->reference);
        $this->assertEquals(5000, $this->driver->fresh()->current_balance);

        $debit = Transaction::where('type', Transaction::TYPE_DEBIT)->sole();
        $this->assertEquals(5000, $debit->amount);
        $this->assertSame(Transaction::SUCCESSFUL, $debit->status);

        $tx = Transaction::where('type', Transaction::TYPE_WITHDRAWAL)->sole();
        $this->assertSame(Transaction::PENDING, $tx->status);
        $this->assertSame($tx->id, $w->transaction_id);
    }

    /** @test */
    public function an_old_app_request_without_method_or_phone_gets_422_update_message()
    {
        $this->withdraw(['amount' => 400])
            ->assertStatus(422)
            ->assertJsonPath('message', "Veuillez mettre à jour l'application pour effectuer un retrait");

        $this->assertSame(0, DriverWithdrawal::count());
    }

    /** @test */
    public function invalid_phone_is_422()
    {
        $this->withdraw($this->valid(['phone' => '123']))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Numéro de téléphone invalide');
    }

    /** @test */
    public function unsupported_method_is_400()
    {
        $this->withdraw($this->valid(['payment_method' => 'bitcoin']))->assertStatus(400);
        $this->assertSame(0, DriverWithdrawal::count());
    }

    /** @test */
    public function amount_above_balance_is_400_solde_insuffisant()
    {
        $this->withdraw($this->valid(['amount' => 15000]))
            ->assertStatus(400)
            ->assertJsonPath('message', 'Solde insuffisant');

        $this->assertEquals(10000, $this->driver->fresh()->current_balance);
    }

    /** @test */
    public function above_the_provider_maximum_is_400()
    {
        app(FakePaymentGateway::class)->maxAmount = 4000;

        $this->withdraw($this->valid())
            ->assertStatus(400)
            ->assertJsonPath('message', 'Montant trop élevé pour un retrait');
        $this->assertSame(0, DriverWithdrawal::count());
    }

    /** @test */
    public function technical_fields_are_not_sent_to_the_driver_app()
    {
        DriverWithdrawal::create([
            'driver_id' => $this->driver->id, 'amount' => 1000, 'fee_amount' => 10, 'net_amount' => 990,
            'currency_code' => 'XOF', 'payment_method' => 'wave', 'recipient_phone' => '+2250700000001',
            'status' => DriverWithdrawal::REJECTED, 'reference' => 'WD-HIDDEN', 'rejection_reason' => 'Numéro douteux',
            'provider' => 'fake', 'provider_transfer_id' => 'tx1', 'last_error' => 'boom', 'attempts' => 2,
            'transfer_sequence' => 2, 'reviewed_by' => 1, 'reviewed_at' => now(), 'next_attempt_at' => now(),
            'approved_notified_at' => now(), 'balance_released_at' => now(),
        ]);

        $item = $this->actingAs($this->driver, 'api-drivers')
            ->getJson('/api/v1/drivers/withdrawals')
            ->assertOk()
            ->json('data.0');

        foreach (['last_error', 'provider_transfer_id', 'reviewed_by', 'attempts', 'next_attempt_at', 'transfer_sequence',
            'approved_notified_at', 'balance_released_at', 'provider'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $item);
        }
        $this->assertSame('Numéro douteux', $item['rejection_reason']);
        $this->assertSame('REJECTED', $item['status']);
        $this->assertSame('WD-HIDDEN', $item['reference']);
        $this->assertSame(990, $item['net_amount']);
        $this->assertArrayHasKey('reviewed_at', $item);
    }

    /** @test */
    public function net_below_100_is_400()
    {
        $this->setting('WITHDRAWAL_FEE_FIXED', '10');

        $this->withdraw($this->valid(['amount' => 100]))
            ->assertStatus(400)
            ->assertJsonPath('message', 'Montant trop faible après frais');
        $this->assertSame(0, DriverWithdrawal::count());
    }

    /** @test */
    public function a_driver_id_in_the_payload_is_ignored()
    {
        $victim = Driver::factory()->create(['current_balance' => 100000, 'old_balance' => 100000]);

        $this->withdraw($this->valid(['driver_id' => $victim->id, 'amount' => 50000]))
            ->assertStatus(400)
            ->assertJsonPath('message', 'Solde insuffisant');
        $this->app['auth']->forgetGuards();

        $this->withdraw($this->valid(['driver_id' => $victim->id, 'amount' => 4000]))
            ->assertOk()
            ->assertJsonPath('data.driver_id', $this->driver->id);

        $this->assertEquals(6000, $this->driver->fresh()->current_balance);
        $this->assertEquals(100000, $victim->fresh()->current_balance);
    }

    /** @test */
    public function provider_not_configured_is_503()
    {
        Setting::where('name', 'PAYMENT_ACTIVE_PROVIDER')->delete();
        Setting::flushCache();

        $this->withdraw($this->valid())->assertStatus(503);
    }

    /** @test */
    public function a_second_open_request_is_refused()
    {
        $this->withdraw($this->valid())->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withdraw($this->valid(['amount' => 1000]))
            ->assertStatus(400)
            ->assertJsonPath('message', 'Vous avez déjà un retrait en cours');

        $this->assertEquals(5000, $this->driver->fresh()->current_balance);
        $this->assertSame(1, Transaction::where('type', Transaction::TYPE_DEBIT)->count());
    }

    /** @test */
    public function the_decision_uses_the_balance_and_open_requests_read_after_the_lock()
    {
        $stale = Driver::find($this->driver->id); // current_balance = 10000
        Driver::whereKey($this->driver->id)->update(['current_balance' => 1000]);

        try {
            app(WithdrawalService::class)->request($stale, 5000, 'wave', '0700000001');
            $this->fail('Le solde en base (1000) aurait dû refuser la demande');
        } catch (PaymentRefused $e) {
            $this->assertSame('Solde insuffisant', $e->getMessage());
        }

        // Une demande ouverte créée entre-temps est aussi vue
        Driver::whereKey($this->driver->id)->update(['current_balance' => 10000]);
        DriverWithdrawal::create([
            'driver_id' => $this->driver->id, 'amount' => 100, 'fee_amount' => 0, 'net_amount' => 100,
            'currency_code' => 'XOF', 'payment_method' => 'wave', 'recipient_phone' => '+2250700000001',
            'status' => DriverWithdrawal::REQUESTED, 'reference' => 'WD-X',
        ]);
        try {
            app(WithdrawalService::class)->request($stale, 5000, 'wave', '0700000001');
            $this->fail('La demande ouverte aurait dû refuser');
        } catch (PaymentRefused $e) {
            $this->assertSame('Vous avez déjà un retrait en cours', $e->getMessage());
        }

        $this->assertEquals(10000, $this->driver->fresh()->current_balance);
    }

    /** @test */
    public function quote_returns_fee_and_net()
    {
        $this->actingAs($this->driver, 'api-drivers')
            ->getJson('/api/v1/drivers/withdrawals/quote?amount=5000&payment_method=wave')
            ->assertOk()
            ->assertJsonPath('data', ['amount' => 5000, 'fee_amount' => 50, 'net_amount' => 4950]);
    }

    /** @test */
    public function list_returns_only_own_withdrawals_newest_first()
    {
        $other = Driver::factory()->create(['current_balance' => 10000, 'old_balance' => 10000]);
        $make = fn (Driver $d, string $ref, string $at) => DriverWithdrawal::create([
            'driver_id' => $d->id, 'amount' => 1000, 'fee_amount' => 10, 'net_amount' => 990,
            'currency_code' => 'XOF', 'payment_method' => 'wave', 'recipient_phone' => '+2250700000001',
            'status' => DriverWithdrawal::SUCCESSFUL, 'reference' => $ref, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $make($this->driver, 'WD-OLD', '2026-01-01 10:00:00');
        $make($this->driver, 'WD-NEW', '2026-02-01 10:00:00');
        $make($other, 'WD-OTHER', '2026-03-01 10:00:00');

        $refs = $this->actingAs($this->driver, 'api-drivers')
            ->getJson('/api/v1/drivers/withdrawals')
            ->assertOk()
            ->json('data.*.reference');

        $this->assertSame(['WD-NEW', 'WD-OLD'], $refs);
    }

    /** @test */
    public function cancel_requested_recredits_once()
    {
        $this->withdraw($this->valid())->assertOk();
        $w = DriverWithdrawal::sole();
        $this->app['auth']->forgetGuards();

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/withdrawals/{$w->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        $w->refresh();
        $this->assertNotNull($w->balance_released_at);
        $this->assertEquals(10000, $this->driver->fresh()->current_balance);
        $this->assertSame(1, Transaction::where('type', Transaction::TYPE_CREDIT)->count());
        $this->assertSame(Transaction::FAILED, Transaction::find($w->transaction_id)->status);

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/withdrawals/{$w->id}/cancel")
            ->assertStatus(400)
            ->assertJsonPath('message', 'Ce retrait ne peut plus être annulé');

        $this->assertEquals(10000, $this->driver->fresh()->current_balance);
        $this->assertSame(1, Transaction::where('type', Transaction::TYPE_CREDIT)->count());
    }

    /** @test */
    public function cancel_approved_is_refused()
    {
        $this->withdraw($this->valid())->assertOk();
        $w = DriverWithdrawal::sole();
        $w->update(['status' => DriverWithdrawal::APPROVED]);
        $this->app['auth']->forgetGuards();

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/withdrawals/{$w->id}/cancel")
            ->assertStatus(400);

        $this->assertEquals(5000, $this->driver->fresh()->current_balance);
    }

    /** @test */
    public function cancel_other_driver_withdrawal_is_404()
    {
        $other = Driver::factory()->create(['current_balance' => 10000, 'old_balance' => 10000]);
        $this->withdraw($this->valid(), $other)->assertOk();
        $w = DriverWithdrawal::sole();
        $this->app['auth']->forgetGuards();

        $this->actingAs($this->driver, 'api-drivers')
            ->putJson("/api/v1/drivers/withdrawals/{$w->id}/cancel")
            ->assertStatus(404);

        $this->assertSame(DriverWithdrawal::REQUESTED, $w->fresh()->status);
    }
}
