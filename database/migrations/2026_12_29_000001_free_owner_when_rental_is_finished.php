<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Une location terminée n'occupe plus son propriétaire, même avant sa date de fin prévue : la contrainte du chauffeur
 * ne porte que sur les réservations en attente, acceptées ou en cours. Celle du véhicule ne change pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceConstraint("status IN ('PAYMENT_PENDING', 'REQUESTED', 'CONFIRMED', 'ONGOING') AND designated_driver_phone IS NULL");
    }

    /** Échoue si un propriétaire a déjà une réservation qui croise une location terminée. */
    public function down(): void
    {
        $this->replaceConstraint("status <> 'CANCELLED' AND designated_driver_phone IS NULL");
    }

    private function replaceConstraint(string $condition): void
    {
        DB::statement('ALTER TABLE rentals DROP CONSTRAINT rentals_driver_no_overlap');
        DB::statement("ALTER TABLE rentals ADD CONSTRAINT rentals_driver_no_overlap EXCLUDE USING gist
            (driver_id WITH =, daterange(start_date, end_date, '[]') WITH &&) WHERE ({$condition})");
    }
};
