<?php

namespace Tests\Feature\Drivers;

use App\Models\Driver;
use App\Models\Transaction;
use Tests\TestCase;

/**
 * Le solde est modifié en SQL (current_balance = current_balance ± montant) : une instance périmée en mémoire
 * (chargeDriver, crédit de dépôt) ne peut pas annuler le débit d'un retrait fait entre-temps.
 */
class DriverBalanceTest extends TestCase
{
    /** @test */
    public function a_stale_instance_cannot_undo_a_concurrent_write()
    {
        $driver = Driver::factory()->create(['current_balance' => 10000, 'old_balance' => 0]);

        $stale = Driver::find($driver->id);
        Driver::find($driver->id)->debitBalance(4000);

        $stale->creditBalance(1500, 77);

        $fresh = $driver->fresh();
        $this->assertEquals(7500, $fresh->current_balance);
        $this->assertEquals(6000, $fresh->old_balance);
        // L'instance utilisée reflète l'état en base
        $this->assertEquals(7500, $stale->current_balance);
        $this->assertEquals(6000, $stale->old_balance);
        $this->assertFalse($stale->isDirty(['current_balance', 'old_balance']));

        $stale->debitBalance(500);
        $this->assertEquals(7000, $driver->fresh()->current_balance);
        $this->assertEquals(7500, $driver->fresh()->old_balance);
    }

    /** @test */
    public function a_null_balance_counts_as_zero()
    {
        $driver = Driver::factory()->create();
        Driver::whereKey($driver->id)->update(['current_balance' => null, 'old_balance' => null]);
        $driver = Driver::find($driver->id);
        $this->assertNull($driver->current_balance);

        $driver->creditBalance(1500);
        $this->assertEquals(1500, $driver->fresh()->current_balance);
        $this->assertEquals(0, $driver->fresh()->old_balance);

        $driver->debitBalance(500);
        $this->assertEquals(1000, $driver->fresh()->current_balance);
        $this->assertEquals(1500, $driver->fresh()->old_balance);
    }

    /** @test */
    public function credit_and_debit_still_record_their_transactions()
    {
        $driver = Driver::factory()->create(['current_balance' => 1000, 'old_balance' => 0]);

        $driver->creditBalance(300, 12);
        $driver->debitBalance(200);

        $credit = Transaction::where('user_id', $driver->id)->where('type', Transaction::TYPE_CREDIT)->sole();
        $this->assertEquals(300, $credit->amount);
        $this->assertTrue((bool) $credit->is_in);
        $this->assertSame(12, (int) $credit->order_id);
        $this->assertSame(Transaction::SUCCESSFUL, $credit->status);
        $this->assertSame('drivers', $credit->user_source);

        $debit = Transaction::where('user_id', $driver->id)->where('type', Transaction::TYPE_DEBIT)->sole();
        $this->assertEquals(200, $debit->amount);
        $this->assertFalse((bool) $debit->is_in);
        $this->assertEquals(1100, $driver->fresh()->current_balance);
    }
}
