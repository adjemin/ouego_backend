<?php

namespace App\Rentals;

use App\Models\Setting;
use App\Rentals\Exceptions\RentalRefused;

/**
 * Réglages du parcours « annonces ». Fermé aux clients tant que RENTAL_MARKETPLACE_ENABLED ne vaut pas 1 ;
 * les chauffeurs peuvent préparer leurs annonces avant l'ouverture.
 */
class RentalMarketplace
{
    /** Longueur d'une période de paiement ; la location de plus de 7 jours se paie période par période. */
    public const PERIOD_DAYS = 7;

    public static function isEnabled(): bool
    {
        return trim((string) Setting::get('RENTAL_MARKETPLACE_ENABLED')) === '1';
    }

    public static function assertOpen(): void
    {
        if (! self::isEnabled()) {
            throw new RentalRefused("La location de véhicules n'est pas encore ouverte", 403);
        }
    }

    public static function commission(): int
    {
        return self::integer('LOCATION_COMMISSION_OUEGO') ?? 5000;
    }

    /** Retenue sur les annulations tardives du client : active, sauf si l'admin met le paramètre à 0. */
    public static function cancellationFeesEnabled(): bool
    {
        return trim((string) Setting::get('RENTAL_CANCELLATION_FEES_ENABLED')) !== '0';
    }

    public static function cancelPenalty(): int
    {
        return self::integer('RENTAL_DRIVER_CANCEL_PENALTY') ?? 5000;
    }

    public static function sameCityRadiusKm(): int
    {
        return self::integer('RENTAL_SAME_CITY_RADIUS_KM') ?? 30;
    }

    public static function driverExpensesPerDay(): ?int
    {
        return self::integer('RENTAL_DRIVER_EXPENSES_PER_DAY') ?: null;
    }

    /** Valeur entière positive ou nulle ; null si le paramètre est vide ou illisible. */
    private static function integer(string $name): ?int
    {
        $value = Setting::get($name);

        return is_numeric($value) ? max(0, (int) round((float) $value)) : null;
    }
}
