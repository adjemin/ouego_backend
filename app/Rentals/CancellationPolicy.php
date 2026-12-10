<?php

namespace App\Rentals;

/**
 * Barèmes d'annulation par le client, choisis par le chauffeur sur son annonce et figés à la réservation.
 * Avant le seuil : tout est remboursé. Après : la livraison et le reste de la location sont remboursés, le
 * pourcentage gardé (sur la location de la période 1) revient au chauffeur, moins la commission.
 */
final class CancellationPolicy
{
    const FLEXIBLE = 'flexible';
    const STANDARD = 'standard';
    const STRICT = 'strict';

    const ALL = [self::FLEXIBLE, self::STANDARD, self::STRICT];

    private const FREE_HOURS = [self::FLEXIBLE => 24, self::STANDARD => 48, self::STRICT => 168];

    private const KEPT_PERCENT = [self::FLEXIBLE => 10, self::STANDARD => 30, self::STRICT => 50];

    private const TEXT = [
        self::FLEXIBLE => 'Remboursement intégral plus de 24 h avant le début. Ensuite, la livraison et 90 % de la location sont remboursées.',
        self::STANDARD => 'Remboursement intégral plus de 48 h avant le début. Ensuite, la livraison et 70 % de la location sont remboursées.',
        self::STRICT => 'Remboursement intégral plus de 7 jours avant le début. Ensuite, la livraison et 50 % de la location sont remboursées.',
    ];

    public static function freeHours(string $policy): int
    {
        return self::FREE_HOURS[$policy] ?? self::FREE_HOURS[self::STANDARD];
    }

    public static function keptPercent(string $policy): int
    {
        return self::KEPT_PERCENT[$policy] ?? self::KEPT_PERCENT[self::STANDARD];
    }

    /** Texte affiché au client ; pour une location de plus de 7 jours, le pourcentage porte sur les 7 premiers jours. */
    public static function describe(string $policy): string
    {
        return self::TEXT[$policy] ?? self::TEXT[self::STANDARD];
    }
}
