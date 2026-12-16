<?php

namespace App\Rentals;

use App\Models\Rental;
use Carbon\Carbon;

/**
 * Journée de travail : le client choisit l'heure d'ouverture de son chantier, la même chaque jour. Une journée (ou une
 * nuit) compte 8 h à partir de cette heure ; jour et nuit, 16 h.
 */
final class WorkDay
{
    private const HOURS = [Rental::SHIFT_DAY => 8, Rental::SHIFT_NIGHT => 8, Rental::SHIFT_DOUBLE => 16];

    /** Première et dernière heure d'ouverture : le prix de jour ne paie pas une nuit, et tout finit avant 07:00 (Rental::endsAt). */
    private const OPENING = [
        Rental::SHIFT_DAY => ['05:00', '14:00'],
        Rental::SHIFT_NIGHT => ['18:00', '22:00'],
        Rental::SHIFT_DOUBLE => ['05:00', '15:00'],
    ];

    private const LABELS = [Rental::SHIFT_DAY => 'de jour', Rental::SHIFT_NIGHT => 'de nuit', Rental::SHIFT_DOUBLE => 'de jour et de nuit'];

    public static function hours(string $shift): int
    {
        return self::HOURS[$shift];
    }

    /** Heure de fin « HH:MM », éventuellement le lendemain. */
    public static function endTime(string $shift, string $startTime): string
    {
        return Carbon::createFromFormat('H:i', $startTime)->addHours(self::hours($shift))->format('H:i');
    }

    /** Message de refus, ou null si l'heure convient au créneau. */
    public static function refusal(string $shift, string $startTime): ?string
    {
        [$from, $to] = self::OPENING[$shift];

        return $startTime >= $from && $startTime <= $to
            ? null
            : 'Pour une location '.self::LABELS[$shift].", choisissez une heure d'ouverture du chantier entre {$from} et {$to}";
    }

    /** Pour l'app : durée et heures d'ouverture possibles de chaque créneau. */
    public static function options(): array
    {
        return array_map(fn (array $opening, string $shift) => [
            'shift' => $shift, 'hours' => self::HOURS[$shift], 'start_from' => $opening[0], 'start_to' => $opening[1],
        ], self::OPENING, array_keys(self::OPENING));
    }
}
