<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Une réservation confiée à un autre conducteur n'occupe plus que son véhicule : la contrainte du chauffeur ne porte
 * que sur les réservations que le propriétaire conduit lui-même.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceConstraint("status <> 'CANCELLED' AND designated_driver_phone IS NULL");
    }

    /** Échoue si un propriétaire a déjà deux réservations qui se croisent grâce à un conducteur désigné. */
    public function down(): void
    {
        $this->replaceConstraint("status <> 'CANCELLED'");
    }

    private function replaceConstraint(string $condition): void
    {
        DB::statement('ALTER TABLE rentals DROP CONSTRAINT rentals_driver_no_overlap');
        DB::statement("ALTER TABLE rentals ADD CONSTRAINT rentals_driver_no_overlap EXCLUDE USING gist
            (driver_id WITH =, daterange(start_date, end_date, '[]') WITH &&) WHERE ({$condition})");
    }
};
