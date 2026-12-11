<?php

namespace Tests\Feature\Payments;

use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Setting;
use App\Models\Transaction;
use App\Payments\Exceptions\PaymentProviderUnavailable;
use App\Payments\PaymentGatewayManager;
use App\Payments\PaymentService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Opérateur simulé : le choix fait sur la page OUEGO suit le vrai parcours de paiement, jamais en production.
 */
class PaymentSimulationTest extends TestCase
{
    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        Http::preventStrayRequests();
        config(['payments.providers.simulation.enabled' => true, 'payments.test_amount' => null]);
        Setting::updateOrCreate(['name' => 'PAYMENT_ACTIVE_PROVIDER'], ['value' => 'simulation']);
        Setting::flushCache();

        $this->driver = Driver::factory()->create(['current_balance' => 1000, 'old_balance' => 1000]);
    }

    /** Recharge de 5000 F ouverte chez l'opérateur simulé. */
    private function deposit(): Payment
    {
        $transaction = Transaction::create([
            'user_id' => $this->driver->id, 'status' => Transaction::CREATED, 'type' => Transaction::TYPE_DEPOSIT,
            'user_source' => 'drivers', 'currency_code' => 'XOF', 'amount' => 5000, 'is_in' => true,
        ]);
        $invoice = Invoice::create([
            'order_id' => $transaction->id, 'customer_id' => $this->driver->id, 'order_source' => 'transactions',
            'reference' => 'WALLET-'.$transaction->id, 'subtotal' => 5000, 'total' => 5000,
            'status' => Invoice::UNPAID, 'currency_code' => 'XOF',
        ]);

        return app(PaymentService::class)->start($invoice, $this->driver->id, 'wave', 'drivers');
    }

    private function path(Payment $payment): string
    {
        return '/payments/simulation/'.$payment->payment_reference;
    }

    private function balance(): int
    {
        return (int) $this->driver->fresh()->current_balance;
    }

    /** @test */
    public function the_payment_url_opens_the_simulated_page()
    {
        $payment = $this->deposit();

        $this->assertSame('simulation', $payment->provider);
        $this->assertStringEndsWith($this->path($payment), $payment->payment_url);
        $this->get($payment->payment_url)->assertOk()->assertSee('5 000 XOF')->assertSee('Wave');
        $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
    }

    /** @test */
    public function the_payment_url_is_https_when_app_url_is()
    {
        config(['app.url' => 'https://api-test.example']);

        $this->assertStringStartsWith('https://', $this->deposit()->payment_url);
    }

    /** @test */
    public function paying_credits_the_wallet_only_once()
    {
        $payment = $this->deposit();

        foreach (['success', 'success', 'error'] as $result) {
            $this->post($this->path($payment), ['result' => $result])
                ->assertRedirect("/payments/return/{$payment->payment_reference}/success");
        }

        $this->assertSame(Payment::STATUS_SUCCESSFUL, $payment->fresh()->status);
        $this->assertSame(Invoice::PAID, Invoice::find($payment->invoice_id)->status);
        $this->assertSame(6000, $this->balance());
    }

    /** @test */
    public function a_failed_payment_is_final_and_credits_nothing()
    {
        $payment = $this->deposit();

        foreach (['error', 'success'] as $result) {
            $this->post($this->path($payment), ['result' => $result])
                ->assertRedirect("/payments/return/{$payment->payment_reference}/error");
        }

        $this->assertSame(Payment::STATUS_FAILED, $payment->fresh()->status);
        $this->assertSame(1000, $this->balance());
        $this->assertSame(0, PaymentRefund::count());
    }

    /** @test */
    public function an_unknown_result_changes_nothing()
    {
        $payment = $this->deposit();

        $this->post($this->path($payment), ['result' => 'x'])->assertStatus(422);

        $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
    }

    /** @test */
    public function an_abandoned_payment_expires()
    {
        $payment = $this->deposit();

        $this->travel(31)->minutes();
        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(Payment::STATUS_EXPIRED, $payment->fresh()->status);
    }

    /** @test */
    public function a_refund_is_accepted_then_confirmed_by_reconcile()
    {
        $payment = $this->deposit();
        $this->post($this->path($payment), ['result' => 'success']);

        $refund = app(PaymentService::class)->refundPayment($payment->fresh(), null);
        $this->assertSame(PaymentRefund::PROCESSING, $refund->status);

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertSame(PaymentRefund::SUCCESSFUL, $refund->fresh()->status);
    }

    /** @test */
    public function the_page_never_touches_a_payment_of_another_provider()
    {
        $payment = $this->deposit();
        $payment->update(['provider' => 'jeko']);

        $this->get($this->path($payment))->assertNotFound();
        $this->post($this->path($payment), ['result' => 'success'])->assertNotFound();
        $this->assertSame(1000, $this->balance());
    }

    /** @test */
    public function the_webhook_route_cannot_confirm_a_simulated_payment()
    {
        $this->postJson('/api/v1/payments/webhook/simulation', ['status' => 'success'])->assertUnauthorized();
    }

    /** @test */
    public function simulation_is_refused_in_production()
    {
        $payment = $this->deposit();
        $this->app['env'] = 'production';

        $this->assertSimulationIsOff($payment);
    }

    /** @test */
    public function simulation_is_refused_when_not_enabled()
    {
        $payment = $this->deposit();
        config(['payments.providers.simulation.enabled' => false]);

        $this->assertSimulationIsOff($payment);
    }

    private function assertSimulationIsOff(Payment $payment): void
    {
        $this->get($this->path($payment))->assertNotFound();
        $this->post($this->path($payment), ['result' => 'success'])->assertNotFound();
        $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame(1000, $this->balance());

        $this->expectException(PaymentProviderUnavailable::class);
        app(PaymentGatewayManager::class)->active();
    }
}
