<?php

namespace Tests\Feature\Rentals;

use App\Jobs\ProcessRefund;
use App\Jobs\SendSms;
use App\Models\PaymentRefund;
use App\Models\RentalPeriod;
use App\Rentals\RentalCancellation;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Tests\Support\CreatesRentals;
use Tests\Support\DrivesLongRentals;
use Tests\TestCase;

/** Cas limites relevés à la relecture finale. */
class LongRentalEdgeCasesTest extends TestCase
{
    use CreatesRentals;
    use DrivesLongRentals;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendSms::class, ProcessRefund::class]);
    }

    /** @test */
    public function a_payment_lower_than_its_period_is_refunded_and_the_period_stays_unpaid()
    {
        $rental = $this->deliveredLongRental();
        $paymentId = $this->payPeriod($rental, 2);
        // Période agrandie pendant que le paiement était en cours
        $this->period($rental, 2)->update(['amount' => 400000]);

        $this->confirmPayment($paymentId);

        $period = $this->period($rental, 2);
        $this->assertSame([RentalPeriod::UNPAID, 0, null], [$period->status, $period->refund_amount, $period->payment_id]);
        $this->assertSame([350000], PaymentRefund::pluck('amount')->map(fn ($a) => (int) $a)->all());

        // Le client repaie le bon montant : rien de plus n'est remboursé
        $this->period($rental, 2)->invoice()->update(['total' => 400000]);
        $this->confirmPayment($this->payPeriod($rental, 2));
        $this->assertSame(RentalPeriod::PAID, $this->period($rental, 2)->status);
        $this->processAt('2026-12-16 09:00:00');
        $this->assertSame(1, PaymentRefund::count());
    }

    /** @test */
    public function cancelling_keeps_the_refund_owed_on_a_late_payment()
    {
        $rental = $this->longRental();
        $period = $this->period($rental, 2);
        $period->update(['status' => RentalPeriod::CANCELLED, 'refund_amount' => 350000]);
        Carbon::setTestNow('2026-12-10 09:00:00');

        app(RentalCancellation::class)->cancel($rental, 'customer', $rental->customer_id, 'Plus besoin');

        $this->assertSame(350000, $period->fresh()->refund_amount);
    }
}
