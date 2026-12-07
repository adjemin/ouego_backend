<?php

namespace App\Payments;

class PhoneNumber
{
    /** Numéro ivoirien au format +225 suivi de 10 chiffres, ou null s'il est invalide. */
    public static function normalizeCi(string $raw): ?string
    {
        $digits = preg_replace('/[\s.\-()]/', '', $raw);

        if (str_starts_with($digits, '+225')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '00225')) {
            $digits = substr($digits, 5);
        } elseif (str_starts_with($digits, '225') && strlen($digits) === 13) {
            $digits = substr($digits, 3);
        }

        return preg_match('/^\d{10}$/', $digits) ? '+225'.$digits : null;
    }
}
