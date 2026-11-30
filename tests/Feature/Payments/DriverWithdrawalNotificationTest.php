<?php

namespace Tests\Feature\Payments;

use App\Events\WithdrawalStatusUpdated;
use App\Models\Driver;
use App\Models\DriverNotification;
use App\Models\DriverWithdrawal;
use App\Models\PaymentRefund;
use App\Models\Transaction;
use App\Payments\Data\GatewayRefundResult;
use App\Payments\WithdrawalService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakePaymentGateway;
use Tests\TestCase;

/** Notifications, re-crédit des refus et événement temps réel des retraits chauffeur. */
class DriverWithdrawalNotificationTest extends TestCase
{
    private FakePaymentGateway $gateway;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Event::fake([WithdrawalStatusUpdated::class]);
        $this->gateway = FakePaymentGateway::install();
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

    private function notifications()
    {
        return DriverNotification::where('driver_id', $this->driver->id)->get();
    }

    private function assertBroadcast(string $status): void
    {
        Event::assertDispatched(WithdrawalStatusUpdated::class, fn ($e) => $e->payload['status'] === $status
            && $e->broadcastOn()[0]->name === 'private-drivers.'.$this->driver->id
            && $e->broadcastAs() === 'withdrawal.status.updated');
    }

    /** @test */
    public function approval_notifies_once()
    {
        $w = $this->withdrawal();
        // Aucun envoi réel : on isole la notification de validation
        $w->update(['next_attempt_at' => now()->addHour()]);

        $this->reconcile();
        $this->reconcile();

        $n = $this->notifications();
        $this->assertCount(1, $n);
        $this->assertSame('Retrait validé', $n[0]->title);
        $this->assertSame("Votre retrait de 5 000 F est validé, l'envoi est en cours", $n[0]->subtitle);
        $this->assertSame('driver_withdrawals', $n[0]->type);
        $this->assertEquals($w->id, $n[0]->data_id);
        $this->assertNotNull($w->fresh()->approved_notified_at);
        $this->assertBroadcast(DriverWithdrawal::APPROVED);
    }

    /** @test */
    public function a_relaunch_after_failed_does_not_renotify_approval()
    {
        $w = $this->withdrawal(['next_attempt_at' => now()->addHour()]);
        $this->reconcile();

        $w->update(['status' => DriverWithdrawal::FAILED]);
        $this->reconcile();
        $w->update(['status' => DriverWithdrawal::APPROVED, 'reviewed_at' => now()]);
        $this->reconcile();

        $this->assertCount(1, $this->notifications()->where('title', 'Retrait validé'));
    }

    /** @test */
    public function success_notifies_with_net_amount()
    {
        $w = $this->withdrawal(['status' => DriverWithdrawal::PROCESSING, 'provider_transfer_id' => 'tx1', 'approved_notified_at' => now()]);
        $this->gateway->nextTransferStatus = new GatewayRefundResult(PaymentRefund::SUCCESSFUL, 'tx1');

        $this->travel(2)->minutes();
        $this->reconcile();

        $n = $this->notifications();
        $this->assertCount(1, $n);
        $this->assertSame('Retrait envoyé', $n[0]->title);
        $this->assertSame('4 950 F (5 000 F moins 50 F de frais) ont été envoyés sur votre compte Wave 07 00 00 00 01', $n[0]->subtitle);
        $this->assertSame('driver_withdrawals', $n[0]->type);
        $this->assertEquals($w->id, $n[0]->data_id);
        $this->assertBroadcast(DriverWithdrawal::SUCCESSFUL);
    }

    /** @test */
    public function success_without_fee_notifies_the_amount_only()
    {
        $this->withdrawal(['fee_amount' => 0, 'net_amount' => 5000, 'status' => DriverWithdrawal::PROCESSING,
            'provider_transfer_id' => 'tx1', 'approved_notified_at' => now()]);
        $this->gateway->nextTransferStatus = new GatewayRefundResult(PaymentRefund::SUCCESSFUL, 'tx1');

        $this->travel(2)->minutes();
        $this->reconcile();

        $this->assertSame('5 000 F ont été envoyés sur votre compte Wave 07 00 00 00 01', $this->notifications()[0]->subtitle);
    }

    /** @test */
    public function a_rejection_recredits_once_and_notifies()
    {
        $w = $this->withdrawal(['status' => DriverWithdrawal::REJECTED, 'rejection_reason' => 'Numéro erroné']);
        $this->driver->update(['current_balance' => 0]);

        $this->reconcile();
        $this->reconcile();

        $this->assertEquals(5000, $this->driver->fresh()->current_balance);
        $n = $this->notifications();
        $this->assertCount(1, $n);
        $this->assertSame('Retrait refusé', $n[0]->title);
        $this->assertSame('Votre retrait de 5 000 F a été refusé : Numéro erroné. Le montant est revenu sur votre solde', $n[0]->subtitle);
        $this->assertSame('driver_withdrawals', $n[0]->type);
        $this->assertEquals($w->id, $n[0]->data_id);
        $this->assertBroadcast(DriverWithdrawal::REJECTED);
    }

    /** @test */
    public function a_cancelled_row_released_by_reconcile_is_not_notified()
    {
        $this->withdrawal(['status' => DriverWithdrawal::CANCELLED, 'reviewed_at' => null]);
        $this->driver->update(['current_balance' => 0]);

        $this->reconcile();

        $this->assertEquals(5000, $this->driver->fresh()->current_balance);
        $this->assertCount(0, $this->notifications());
    }

    /** @test */
    public function failed_is_not_notified_to_the_driver()
    {
        $this->withdrawal(['status' => DriverWithdrawal::FAILED, 'approved_notified_at' => now()]);

        $this->reconcile();

        $this->assertCount(0, $this->notifications());
    }

    /** @test */
    public function each_status_change_broadcasts()
    {
        $service = app(WithdrawalService::class);

        $w = $service->request($this->driver, 5000, 'wave', '0700000001');
        $this->assertBroadcast(DriverWithdrawal::REQUESTED);

        $service->cancelByDriver($w);
        $this->assertBroadcast(DriverWithdrawal::CANCELLED);

        $a = $this->withdrawal();
        $service->process($a->id);
        $this->assertBroadcast(DriverWithdrawal::PROCESSING);

        $this->gateway->nextTransferStatus = new GatewayRefundResult(PaymentRefund::SUCCESSFUL, $a->fresh()->provider_transfer_id);
        $service->refresh($a->fresh());
        $this->assertBroadcast(DriverWithdrawal::SUCCESSFUL);
    }

    /** @test */
    public function failed_transition_broadcasts()
    {
        config(['payments.refund_max_attempts' => 1]);
        $a = $this->withdrawal();
        $this->gateway->nextTransfer = new GatewayRefundResult(PaymentRefund::FAILED, null, 'refus');

        app(WithdrawalService::class)->process($a->id);

        $this->assertBroadcast(DriverWithdrawal::FAILED);
    }
}
