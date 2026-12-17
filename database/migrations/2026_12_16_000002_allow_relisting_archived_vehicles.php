<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Une annonce supprimée par le chauffeur mais liée à des réservations passées est archivée (status ARCHIVED).
 * Un véhicule garde une seule annonce, sans compter celles qui sont archivées.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE rental_listings DROP CONSTRAINT rental_listings_engin_id_unique');
        DB::statement("CREATE UNIQUE INDEX rental_listings_engin_id_unique ON rental_listings (engin_id) WHERE (status <> 'ARCHIVED')");
    }

    /** Échoue si un véhicule a été remis en annonce après un archivage : ses deux annonces ne peuvent plus coexister. */
    public function down(): void
    {
        DB::statement('DROP INDEX rental_listings_engin_id_unique');
        DB::statement('ALTER TABLE rental_listings ADD CONSTRAINT rental_listings_engin_id_unique UNIQUE (engin_id)');
    }
};
