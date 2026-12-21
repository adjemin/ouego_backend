<?php

namespace App\Rentals;

use Carbon\Carbon;

/**
 * Ce que le client perd en annulant une réservation acceptée. Un seul barème, le même pour toutes les annonces : plus
 * l'annulation est proche du début, plus la part gardée est grande. Elle porte sur la location de la période 1 et
 * revient au chauffeur, moins la commission ; la livraison et le reste sont remboursés.
 */
final class CancellationPolicy
{
    /** Barème par paliers. */
    const TIERED = 'tiered';

    /** Règles désactivées par l'admin (RENTAL_CANCELLATION_FEES_ENABLED = 0) : rien n'est retenu. */
    const FREE = 'free';

    /** Anciennes politiques choisies par le chauffeur : encore valables pour les réservations faites avec elles. */
    const FLEXIBLE = 'flexible';
    const STANDARD = 'standard';
    const STRICT = 'strict';

    /** Heures avant le premier jour à 00:00 => pourcentage gardé à partir de là, du plus proche au plus lointain. */
    private const TIERS = [
        self::TIERED => [24 => 50, 48 => 30, 168 => 10],
        self::FREE => [],
        self::FLEXIBLE => [24 => 10],
        self::STANDARD => [48 => 30],
        self::STRICT => [168 => 50],
    ];

    /** Affichés tels quels au client ; au-delà de 7 jours, le pourcentage porte sur les 7 premiers jours. */
    private const FREE_TEXT = 'Annulation gratuite avant la livraison du véhicule : vous êtes remboursé en totalité.';

    private const TIERED_TEXT = 'Annulation gratuite plus de 7 jours avant le début. Ensuite, une part du prix de la location est retenue : '
        .'10 % entre 7 jours et 48 h avant, 30 % entre 48 h et 24 h avant, 50 % à moins de 24 h. La livraison est toujours remboursée.';

    /** Règle des nouvelles réservations, figée sur chacune : activer ou désactiver ne change pas les réservations déjà faites. */
    public static function current(): string
    {
        return RentalMarketplace::cancellationFeesEnabled() ? self::TIERED : self::FREE;
    }

    /** @return array{code: string, text: string} */
    public static function describeCurrent(): array
    {
        $code = self::current();

        return ['code' => $code, 'text' => $code === self::FREE ? self::FREE_TEXT : self::TIERED_TEXT];
    }

    public static function keptPercent(string $policy, Carbon $start, Carbon $at): int
    {
        foreach (self::TIERS[$policy] ?? self::TIERS[self::STANDARD] as $hours => $percent) {
            if ($at->gte($start->copy()->subHours($hours))) {
                return $percent;
            }
        }

        return 0;
    }
}
