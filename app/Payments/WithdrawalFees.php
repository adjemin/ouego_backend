<?php

namespace App\Payments;

use App\Models\Setting;

/**
 * Frais de retrait : pourcentage (général ou par moyen de paiement) arrondi à l'entier supérieur, plus un fixe.
 */
class WithdrawalFees
{
    /** @return array{amount:int, fee_amount:int, net_amount:int} */
    public static function quote(int $amount, string $method): array
    {
        $percent = self::number('WITHDRAWAL_FEE_PERCENT_'.strtoupper($method)) ?? self::number('WITHDRAWAL_FEE_PERCENT') ?? 0.0;
        $fixed = self::number('WITHDRAWAL_FEE_FIXED') ?? 0.0;

        $fee = (int) ceil(round($amount * $percent / 100, 6)) + (int) round($fixed);
        $fee = max(0, min($fee, $amount));

        return ['amount' => $amount, 'fee_amount' => $fee, 'net_amount' => $amount - $fee];
    }

    private static function number(string $key): ?float
    {
        $value = Setting::get($key);

        return is_numeric($value) ? (float) $value : null;
    }
}
