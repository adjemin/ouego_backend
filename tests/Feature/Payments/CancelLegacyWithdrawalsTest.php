<?php

namespace Tests\Feature\Payments;

use App\Models\Driver;
use App\Models\DriverNotification;
use App\Models\DriverWithdrawal;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Transaction;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class CancelLegacyWithdrawalsTest extends TestCase
{
    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->driver = Driver::factory()->create(['current_balance' => 20000, 'old_balance' => 20000]);
    }

    /** @test */
    public function it_cancels_legacy_withdrawals_without_moving_the_balance()
    {
        [$transaction, $payment] = $this->legacy(5000);

        $this->artisan('withdrawals:cancel-legacy')->expectsOutput('1')->assertExitCode(0);

        $this->assertSame(Transaction::FAILED, $transaction->fresh()->status);
        $this->assertSame(Payment::STATUS_CANCELLED, $payment->fresh()->status);
        $this->assertEquals(20000, $this->driver->fresh()->current_balance);

        $notifications = DriverNotification::where('driver_id', $this->driver->id)->get();
        $this->assertCount(1, $notifications);
        $this->assertSame('Retrait annulé', $notifications[0]->title);
        $this->assertSame("Votre demande de retrait de 5 000 F a été annulée suite à une mise à jour. Vous pouvez en faire une nouvelle depuis l'application.", $notifications[0]->subtitle);
        $this->assertSame('transactions', $notifications[0]->type);
        $this->assertSame($transaction->id, (int) $notifications[0]->data_id);

        $this->artisan('withdrawals:cancel-legacy')->expectsOutput('0')->assertExitCode(0);
        $this->assertSame(1, DriverNotification::count());
    }

    /** @test */
    public function dry_run_changes_nothing()
    {
        [$transaction, $payment] = $this->legacy(5000);

        $this->artisan('withdrawals:cancel-legacy', ['--dry-run' => true])->expectsOutput('1')->assertExitCode(0);

        $this->assertSame(Transaction::CREATED, $transaction->fresh()->status);
        $this->assertSame(Payment::STATUS_INITIATED, $payment->fresh()->status);
        $this->assertSame(0, DriverNotification::count());
    }

    /** @test */
    public function it_leaves_new_flow_withdrawals_and_other_transactions_alone()
    {
        $new = Transaction::create([
            'user_id' => $this->driver->id, 'user_source' => 'drivers', 'type' => Transaction::TYPE_WITHDRAWAL,
            'currency_code' => 'XOF', 'amount' => 3000, 'is_in' => false, 'status' => Transaction::CREATED,
        ]);
        DriverWithdrawal::create([
            'driver_id' => $this->driver->id, 'transaction_id' => $new->id, 'amount' => 3000, 'fee_amount' => 0, 'net_amount' => 3000,
            'currency_code' => 'XOF', 'payment_method' => 'wave', 'recipient_phone' => '+2250700000001',
            'status' => DriverWithdrawal::REQUESTED, 'reference' => 'WD-NEW',
        ]);
        $deposit = Transaction::create([
            'user_id' => $this->driver->id, 'user_source' => 'drivers', 'type' => Transaction::TYPE_DEPOSIT,
            'currency_code' => 'XOF', 'amount' => 3000, 'is_in' => true, 'status' => Transaction::CREATED,
        ]);

        $this->artisan('withdrawals:cancel-legacy')->expectsOutput('0')->assertExitCode(0);

        $this->assertSame(Transaction::CREATED, $new->fresh()->status);
        $this->assertSame(Transaction::CREATED, $deposit->fresh()->status);
    }

    /** @test */
    public function a_failed_notification_is_logged_and_the_batch_continues()
    {
        Log::spy();
        [$first] = $this->legacy(5000);
        [$second] = $this->legacy(7000);
        DriverNotification::creating(function (DriverNotification $n) use ($first) {
            if ((int) $n->data_id === $first->id) {
                throw new \RuntimeException('push down');
            }
        });

        $this->artisan('withdrawals:cancel-legacy')->expectsOutput('2')->assertExitCode(0);

        $this->assertSame(Transaction::FAILED, $first->fresh()->status);
        $this->assertSame(Transaction::FAILED, $second->fresh()->status);
        $this->assertSame([$second->id], DriverNotification::pluck('data_id')->map(fn ($id) => (int) $id)->all());
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context) => $message === 'withdrawals:cancel-legacy : notification du chauffeur impossible'
                && $context['transaction_id'] === $first->id)
            ->once();
    }

    /** @test */
    public function the_old_generic_webhook_is_gone()
    {
        $this->postJson('/api/v1/payments/webhook', ['transaction_id' => 'X', 'status' => 'SUCCESSFUL'])->assertStatus(404);
    }

    private function legacy(int $amount): array
    {
        $transaction = Transaction::create([
            'user_id' => $this->driver->id, 'user_source' => 'drivers', 'type' => Transaction::TYPE_WITHDRAWAL,
            'currency_code' => 'XOF', 'amount' => $amount, 'is_in' => false, 'status' => Transaction::CREATED,
        ]);
        $invoice = Invoice::create([
            'order_id' => $transaction->id, 'order_source' => 'transactions', 'customer_id' => $this->driver->id,
            'reference' => 'INV-'.$transaction->id, 'total' => $amount, 'status' => Invoice::UNPAID, 'currency_code' => 'XOF',
        ]);
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'payment_reference' => 'OLD-'.$transaction->id, 'amount' => $amount,
            'status' => Payment::STATUS_INITIATED, 'is_waiting' => true, 'is_completed' => false,
        ]);

        return [$transaction, $payment];
    }
}
