<?php

namespace Tests\Feature\Payments;

use App\Models\Setting;
use App\Payments\WithdrawalFees;
use Tests\TestCase;

class WithdrawalFeesTest extends TestCase
{
    private function setting(string $name, string $value): void
    {
        Setting::updateValue($name, $value);
        Setting::flushCache();
    }

    /** @test */
    public function no_setting_means_no_fee()
    {
        $this->assertSame(['amount' => 5000, 'fee_amount' => 0, 'net_amount' => 5000], WithdrawalFees::quote(5000, 'wave'));
    }

    /** @test */
    public function percent_fee()
    {
        $this->setting('WITHDRAWAL_FEE_PERCENT', '1');

        $this->assertSame(['amount' => 5000, 'fee_amount' => 50, 'net_amount' => 4950], WithdrawalFees::quote(5000, 'wave'));
    }

    /** @test */
    public function percent_is_rounded_up_and_fixed_is_added()
    {
        $this->setting('WITHDRAWAL_FEE_PERCENT', '1.5');
        $this->setting('WITHDRAWAL_FEE_FIXED', '25');

        $this->assertSame(41, WithdrawalFees::quote(1001, 'wave')['fee_amount']);
    }

    /** @test */
    public function method_percent_overrides_general_one()
    {
        $this->setting('WITHDRAWAL_FEE_PERCENT', '1');
        $this->setting('WITHDRAWAL_FEE_PERCENT_WAVE', '2');

        $this->assertSame(100, WithdrawalFees::quote(5000, 'wave')['fee_amount']);
        $this->assertSame(50, WithdrawalFees::quote(5000, 'orange')['fee_amount']);
    }
}
