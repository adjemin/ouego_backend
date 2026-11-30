<?php

namespace Tests\Feature\Payments;

use App\Models\Driver;
use App\Models\DriverWithdrawal;
use App\Models\PaymentRefund;
use App\Models\Setting;
use App\Models\Transaction;
use App\Payments\Data\GatewayRefundResult;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\FakePaymentGateway;
use Tests\TestCase;

/**
 * Envoi d'un retrait validé par l'admin (APPROVED) en transfert Mobile Money, nouveaux essais et webhook.
 */
class DriverWithdrawalSendTest extends TestCase
{
    private FakePaymentGateway $gateway;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        $this->gateway = FakePaymentGateway::install();
        // Solde déjà débité à la demande
        $this->driver = Driver::factory()->create(['current_balance' => 5000, 'old_balance' => 5000]);
    }

    private function withdrawal(array $override = []): DriverWithdrawal
    {
        $transaction = Transaction::create([
            'user_id' => $this->driver->id,
            'status' => Transaction::PENDING,
            'type' => Transaction::TYPE_WITHDRAWAL,
            'user_source' => $this->driver->getTable(),
            'currency_code' => 'XOF',
            'amount' => 5000,
            'is_in' => false,
        ]);

        return DriverWithdrawal::create(array_merge([
            'driver_id' => $this->driver->id,
            'transaction_id' => $transaction->id,
            'amount' => 5000,
            'fee_amount' => 50,
            'net_amount' => 4950,
            'currency_code' => 'XOF',
            'payment_method' => 'wave',
            'recipient_phone' => '+2250700000001',
            'status' => DriverWithdrawal::APPROVED,
            'provider' => 'fake',
            'reference' => 'WD-'.Str::ulid(),
            'reviewed_by' => 1,
            'reviewed_at' => now(),
        ], $override))->fresh();
    }

    private function reconcile(): void
    {
        $this->artisan('payments:reconcile')->assertSuccessful();
    }

    private function transferWebhook(?string $transferId, ?string $reference, string $provider = 'fake')
    {
        return $this->postJson("/api/v1/payments/webhook/{$provider}", array_filter([
            'provider_payment_id' => $transferId,
            'reference' => $reference,
            'kind' => 'transfer',
        ]), ['X-Fake-Signature' => 'ok']);
    }

    /** @return list<string> */
    private function sentReferences(): array
    {
        return array_map(fn ($r) => $r->reference, $this->gateway->transferRequests);
    }

    /** @test */
    public function an_approved_withdrawal_is_sent_with_the_net_amount()
    {
        $w = $this->withdrawal();

        $this->reconcile();

        $this->assertCount(1, $this->gateway->transferRequests);
        $request = $this->gateway->transferRequests[0];
        $this->assertSame(4950, $request->amount);
        $this->assertSame('wave', $request->method);
        $this->assertSame($w->reference.'-1', $request->reference);
        $this->assertSame('+2250700000001', $request->recipientPhone);
        $this->assertSame('Retrait OUEGO '.$w->reference, $request->description);

        $w->refresh();
        $this->assertSame(DriverWithdrawal::PROCESSING, $w->status);
        $this->assertSame('fake', $w->provider);
        $this->assertNotEmpty($w->provider_transfer_id);
        $this->assertSame(1, $w->attempts);

        // Déjà en cours : jamais renvoyé
        $this->travel(2)->minutes();
        $this->reconcile();
        $this->assertCount(1, $this->gateway->transferRequests);
    }

    /** @test */
    public function a_requested_withdrawal_is_never_sent()
    {
        $this->withdrawal(['status' => DriverWithdrawal::REQUESTED]);
        $this->withdrawal(['status' => DriverWithdrawal::FAILED]);
        $this->withdrawal(['status' => DriverWithdrawal::REJECTED]);
        $this->withdrawal(['status' => DriverWithdrawal::CANCELLED]);

        $this->reconcile();

        $this->assertCount(0, $this->gateway->transferRequests);
    }

    /** @test */
    public function processing_then_success_marks_successful()
    {
        $w = $this->withdrawal();
        $this->reconcile();

        $this->gateway->nextTransferStatus = new GatewayRefundResult(PaymentRefund::SUCCESSFUL, $w->fresh()->provider_transfer_id);

        // Relu seulement une minute après le dernier changement
        $this->reconcile();
        $this->assertSame(DriverWithdrawal::PROCESSING, $w->fresh()->status);

        $this->travel(2)->minutes();
        $this->reconcile();

        $w->refresh();
        $this->assertSame(DriverWithdrawal::SUCCESSFUL, $w->status);
        $this->assertNotNull($w->sent_at);
        $this->assertSame(Transaction::SUCCESSFUL, Transaction::find($w->transaction_id)->status);
        $this->assertEquals(5000, $this->driver->fresh()->current_balance);
        $this->assertCount(1, $this->gateway->transferRequests);
    }

    /** @test */
    public function a_409_is_processing_without_id_and_the_webhook_attaches_it()
    {
        $this->gateway->nextTransfer = new GatewayRefundResult(PaymentRefund::PROCESSING, null);
        $w = $this->withdrawal();

        $this->reconcile();
        $w->refresh();
        $this->assertSame(DriverWithdrawal::PROCESSING, $w->status);
        $this->assertNull($w->provider_transfer_id);

        $this->transferWebhook('tx9', $w->reference.'-1')->assertOk();

        $w->refresh();
        $this->assertSame('tx9', $w->provider_transfer_id);
        $this->assertSame(DriverWithdrawal::PROCESSING, $w->status);
        $this->assertCount(1, $this->gateway->transferRequests);
    }

    /** @test */
    public function a_definitive_refusal_retries_with_a_new_reference()
    {
        $this->gateway->nextTransfer = new GatewayRefundResult(PaymentRefund::FAILED, null, 'Numéro invalide');
        $w = $this->withdrawal();

        $this->reconcile();

        $w->refresh();
        $this->assertSame(DriverWithdrawal::APPROVED, $w->status);
        $this->assertSame(2, $w->transfer_sequence);
        $this->assertSame(1, $w->attempts);
        $this->assertSame('Numéro invalide', $w->last_error);
        $this->assertTrue($w->next_attempt_at->between(now()->addMinutes(5)->subSeconds(5), now()->addMinutes(5)->addSeconds(5)));

        // Pas de nouvel essai avant l'échéance
        $this->reconcile();
        $this->assertCount(1, $this->gateway->transferRequests);

        $this->gateway->nextTransfer = null;
        $this->travel(6)->minutes();
        $this->reconcile();

        $this->assertSame([$w->reference.'-1', $w->reference.'-2'], $this->sentReferences());
        $this->assertSame(DriverWithdrawal::PROCESSING, $w->fresh()->status);
    }

    /** @test */
    public function a_transfer_reported_failed_while_processing_retries_with_a_new_reference()
    {
        $w = $this->withdrawal();
        $this->reconcile();
        $this->gateway->nextTransferStatus = new GatewayRefundResult(PaymentRefund::FAILED, $w->fresh()->provider_transfer_id, 'error');

        $this->travel(2)->minutes();
        $this->reconcile();

        $w->refresh();
        $this->assertSame(DriverWithdrawal::APPROVED, $w->status);
        $this->assertNull($w->provider_transfer_id);
        $this->assertSame(2, $w->transfer_sequence);

        $this->gateway->nextTransferStatus = null;
        $this->travel(6)->minutes();
        $this->reconcile();

        $this->assertSame([$w->reference.'-1', $w->reference.'-2'], $this->sentReferences());
    }

    /** @test */
    public function an_ambiguous_error_retries_with_the_same_reference()
    {
        $this->gateway->failTransfer = true;
        $w = $this->withdrawal();

        $this->reconcile();
        $this->travel(6)->minutes();
        $this->reconcile();

        // Le premier transfert a peut-être été créé : même référence, l'opérateur dédoublonne
        $this->assertSame([$w->reference.'-1', $w->reference.'-1'], $this->sentReferences());
        $w->refresh();
        $this->assertSame(1, $w->transfer_sequence);
        $this->assertSame(2, $w->attempts);
        $this->assertSame(DriverWithdrawal::APPROVED, $w->status);
    }

    /** @test */
    public function five_failures_mark_failed_and_log_critical()
    {
        Log::spy();
        $this->gateway->nextTransfer = new GatewayRefundResult(PaymentRefund::FAILED, null, 'Solde opérateur insuffisant');
        $w = $this->withdrawal();

        $this->reconcile();
        foreach (range(1, 4) as $ignored) {
            $this->travel(61)->minutes();
            $this->reconcile();
        }

        $w->refresh();
        $this->assertCount(5, $this->gateway->transferRequests);
        $this->assertCount(5, array_unique($this->sentReferences()));
        $this->assertSame(DriverWithdrawal::FAILED, $w->status);
        $this->assertSame(5, $w->attempts);
        $this->assertNull($w->next_attempt_at);
        $this->assertSame('Solde opérateur insuffisant', $w->last_error);
        // Le solde reste débité : l'admin relance ou rejette
        $this->assertEquals(5000, $this->driver->fresh()->current_balance);
        Log::shouldHaveReceived('critical')->withArgs(fn ($message) => $message === 'Retrait en échec')->once();

        $this->travel(61)->minutes();
        $this->reconcile();
        $this->assertCount(5, $this->gateway->transferRequests);
    }

    /** @test */
    public function provider_unavailable_postpones_without_consuming_an_attempt()
    {
        Setting::updateOrCreate(['name' => 'PAYMENT_ACTIVE_PROVIDER'], ['value' => 'inconnu']);
        Setting::flushCache();
        $w = $this->withdrawal();

        $this->reconcile();

        $w->refresh();
        $this->assertCount(0, $this->gateway->transferRequests);
        $this->assertSame(DriverWithdrawal::APPROVED, $w->status);
        $this->assertSame(0, $w->attempts);
        $this->assertSame(1, $w->transfer_sequence);
        $this->assertNotNull($w->last_error);
        $this->assertTrue($w->next_attempt_at->isFuture());

        // L'opérateur revient : envoyé à l'échéance, avec la première référence
        Setting::updateOrCreate(['name' => 'PAYMENT_ACTIVE_PROVIDER'], ['value' => 'fake']);
        Setting::flushCache();
        $this->travel(6)->minutes();
        $this->reconcile();

        $this->assertSame([$w->reference.'-1'], $this->sentReferences());
        $this->assertSame(1, $w->fresh()->attempts);
    }

    /** @test */
    public function a_relaunched_withdrawal_keeps_its_provider()
    {
        // Relance admin après FAILED : séquence incrémentée, essais remis à zéro
        $w = $this->withdrawal(['transfer_sequence' => 2, 'attempts' => 0]);
        Setting::updateOrCreate(['name' => 'PAYMENT_ACTIVE_PROVIDER'], ['value' => 'inconnu']);
        Setting::flushCache();

        $this->reconcile();

        $this->assertSame([$w->reference.'-2'], $this->sentReferences());
        $this->assertSame('fake', $w->fresh()->provider);
    }

    /** @test */
    public function the_transfer_webhook_finds_a_withdrawal_by_transfer_id()
    {
        $w = $this->withdrawal(['status' => DriverWithdrawal::PROCESSING, 'provider_transfer_id' => 'tx1', 'attempts' => 1]);
        $this->gateway->nextTransferStatus = new GatewayRefundResult(PaymentRefund::SUCCESSFUL, 'tx1');

        $this->transferWebhook('tx1', null)->assertOk()->assertJsonPath('message', 'received');

        $w->refresh();
        $this->assertSame(DriverWithdrawal::SUCCESSFUL, $w->status);
        $this->assertNotNull($w->sent_at);
        $this->assertSame(Transaction::SUCCESSFUL, Transaction::find($w->transaction_id)->status);
    }

    /** @test */
    public function the_transfer_webhook_finds_a_withdrawal_by_reference()
    {
        $w = $this->withdrawal(['status' => DriverWithdrawal::PROCESSING, 'provider_transfer_id' => 'tx1', 'attempts' => 1]);
        $this->gateway->nextTransferStatus = new GatewayRefundResult(PaymentRefund::SUCCESSFUL, 'tx1');

        $this->transferWebhook(null, $w->reference.'-1')->assertOk()->assertJsonPath('message', 'received');

        $this->assertSame(DriverWithdrawal::SUCCESSFUL, $w->fresh()->status);
    }

    /** @test */
    public function the_transfer_webhook_ignores_a_withdrawal_of_another_provider()
    {
        $w = $this->withdrawal(['status' => DriverWithdrawal::PROCESSING, 'provider' => 'jeko', 'provider_transfer_id' => 'tx1']);
        $this->gateway->nextTransferStatus = new GatewayRefundResult(PaymentRefund::SUCCESSFUL, 'tx1');

        $this->transferWebhook('tx1', $w->reference.'-1')->assertOk()->assertJsonPath('message', 'unknown transfer');

        $this->assertSame(DriverWithdrawal::PROCESSING, $w->fresh()->status);
    }

    /** @test */
    public function the_transfer_webhook_does_not_attach_an_old_reference()
    {
        // Le transfert -1 a été refusé, -2 a répondu 409 : un webhook tardif sur -1 ne doit rien rattacher
        $w = $this->withdrawal(['status' => DriverWithdrawal::PROCESSING, 'transfer_sequence' => 2, 'attempts' => 2]);

        Log::spy();

        $this->transferWebhook('tx-old', $w->reference.'-1')->assertOk();

        $this->assertNull($w->fresh()->provider_transfer_id);
        $this->assertSame(DriverWithdrawal::PROCESSING, $w->fresh()->status);
        // Le transfert -1 a pu partir en plus du -2 : à vérifier chez Jèko
        Log::shouldHaveReceived('critical')
            ->withArgs(fn ($message, $context) => $message === 'Retrait : transfert d\'une ancienne référence signalé — possible double paiement'
                && $context === [
                    'withdrawal_id' => $w->id,
                    'reference' => $w->reference.'-1',
                    'transfer_id' => 'tx-old',
                    'current_reference' => $w->reference.'-2',
                ])
            ->once();
    }

    /** @test */
    public function the_transfer_webhook_flags_another_transfer_of_an_attached_withdrawal()
    {
        $w = $this->withdrawal(['status' => DriverWithdrawal::PROCESSING, 'provider_transfer_id' => 'tx1', 'attempts' => 1]);
        Log::spy();

        $this->transferWebhook('tx-other', $w->reference.'-1')->assertOk();

        $this->assertSame('tx1', $w->fresh()->provider_transfer_id);
        Log::shouldHaveReceived('critical')
            ->withArgs(fn ($message, $context) => $message === 'Retrait : transfert d\'une ancienne référence signalé — possible double paiement'
                && $context['transfer_id'] === 'tx-other')
            ->once();
    }

    /** @test */
    public function the_current_transfer_webhook_does_not_flag_anything()
    {
        $w = $this->withdrawal(['status' => DriverWithdrawal::PROCESSING, 'provider_transfer_id' => 'tx1', 'attempts' => 1]);
        Log::spy();

        $this->transferWebhook('tx1', $w->reference.'-1')->assertOk();

        Log::shouldNotHaveReceived('critical');
    }

    /** @test */
    public function the_webhook_attaches_an_approved_withdrawal_after_an_ambiguous_error_and_nothing_is_resent()
    {
        $this->gateway->failTransfer = true;
        $w = $this->withdrawal();
        $this->reconcile();
        $this->assertSame(DriverWithdrawal::APPROVED, $w->fresh()->status);
        $this->gateway->failTransfer = false;

        // Le premier envoi était bien parti : Jèko le signale
        $this->transferWebhook('tx9', $w->reference.'-1')->assertOk();

        $w->refresh();
        $this->assertSame(DriverWithdrawal::PROCESSING, $w->status);
        $this->assertSame('tx9', $w->provider_transfer_id);
        $this->assertNull($w->next_attempt_at);

        $this->travel(6)->minutes();
        $this->reconcile();
        $this->assertCount(1, $this->gateway->transferRequests);
        $this->assertSame(DriverWithdrawal::PROCESSING, $w->fresh()->status);
    }

    /** @test */
    public function the_webhook_attaches_a_failed_withdrawal_and_nothing_is_resent()
    {
        $w = $this->withdrawal(['status' => DriverWithdrawal::FAILED, 'attempts' => 5, 'transfer_sequence' => 5, 'last_error' => 'Solde opérateur insuffisant']);

        $this->transferWebhook('tx5', $w->reference.'-5')->assertOk();

        $w->refresh();
        $this->assertSame(DriverWithdrawal::PROCESSING, $w->status);
        $this->assertSame('tx5', $w->provider_transfer_id);

        $this->travel(61)->minutes();
        $this->reconcile();
        $this->assertCount(0, $this->gateway->transferRequests);
        $this->assertSame(DriverWithdrawal::PROCESSING, $w->fresh()->status);
    }

    /** @test */
    public function a_webhook_error_still_answers_200()
    {
        $w = $this->withdrawal(['status' => DriverWithdrawal::PROCESSING, 'provider_transfer_id' => 'tx1']);
        $this->gateway->nextTransferStatus = new GatewayRefundResult(PaymentRefund::SUCCESSFUL, 'tx1');
        $this->mock(\App\Payments\WithdrawalService::class)->shouldReceive('refresh')->andThrow(new \RuntimeException('boom'));

        $this->transferWebhook('tx1', null)->assertOk();
    }

    /** @test */
    public function a_refund_transfer_webhook_is_unchanged()
    {
        $refund = PaymentRefund::create([
            'payment_id' => 999,
            'provider' => 'fake',
            'amount' => 1000,
            'currency_code' => 'XOF',
            'reference' => 'RF-PAY-1',
            'recipient_phone' => '+2250700000001',
            'recipient_method' => 'wave',
            'status' => PaymentRefund::PROCESSING,
            'provider_refund_id' => 'rf1',
        ]);
        $this->gateway->nextRefundStatus = new GatewayRefundResult(PaymentRefund::SUCCESSFUL, 'rf1');

        $this->transferWebhook('rf1', $refund->providerReference())->assertOk()->assertJsonPath('message', 'received');

        $this->assertSame(PaymentRefund::SUCCESSFUL, $refund->fresh()->status);
        $this->assertSame(1, $this->gateway->refundStatusCalls);
    }

    /** @test */
    public function a_withdrawal_stuck_in_processing_alerts_once()
    {
        Log::spy();
        $this->gateway->nextTransfer = new GatewayRefundResult(PaymentRefund::PROCESSING, null);
        $this->withdrawal();
        $this->reconcile();

        $this->travel(25)->hours();
        $this->reconcile();
        $this->reconcile();

        Log::shouldHaveReceived('critical')->withArgs(fn ($message) => $message === 'Retrait bloqué en cours de transfert')->once();
    }

    /** @test */
    public function the_stuck_alert_keeps_the_real_error()
    {
        Log::spy();
        $w = $this->withdrawal(['status' => DriverWithdrawal::PROCESSING, 'attempts' => 1, 'last_error' => 'Réseau coupé']);

        $this->travel(25)->hours();
        $this->reconcile();
        $this->travel(25)->hours();
        $this->reconcile();

        $this->assertSame('Réseau coupé | '.\App\Console\Commands\ReconcilePayments::STUCK_REFUND_MARK, $w->fresh()->last_error);
        Log::shouldHaveReceived('critical')->withArgs(fn ($message) => $message === 'Retrait bloqué en cours de transfert')->once();
    }
}
