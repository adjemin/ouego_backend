<?php

namespace App\Sms;

use App\Payments\PhoneNumber;

/** Réseau ivoirien d'un numéro, d'après son préfixe. Un numéro porté garde le réseau de son préfixe. */
class SmsNetwork
{
    private const PREFIXES = ['07' => 'orange', '05' => 'mtn', '01' => 'moov'];

    /** Numéro international avec +. Un numéro local de 10 chiffres est ivoirien. */
    public static function normalize(string $raw): string
    {
        $phone = preg_replace('/[\s.\-()]/', '', $raw);
        // Aucun indicatif de pays ne commence par 0 : « +07… » est un numéro local
        $phone = preg_replace('/^\+(?=0)/', '', $phone);

        return PhoneNumber::normalizeCi($phone) ?? '+'.preg_replace('/^(\+|00)/', '', $phone);
    }

    /** orange, mtn, moov, ou null si le réseau est inconnu ou étranger. */
    public static function of(string $phone): ?string
    {
        return preg_match('/^\+225(\d{2})\d{8}$/', $phone, $match) ? (self::PREFIXES[$match[1]] ?? null) : null;
    }
}
