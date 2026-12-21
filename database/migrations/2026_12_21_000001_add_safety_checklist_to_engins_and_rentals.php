<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engins', fn (Blueprint $table) => $table->jsonb('safety_checklist')->nullable()
            ->comment('Points de sécurité déclarés par le chauffeur : {code: conforme}. Vide : non renseignée'));
        Schema::table('rentals', fn (Blueprint $table) => $table->jsonb('safety_checklist')->nullable()
            ->comment('Checklist du véhicule telle que déclarée au moment de la livraison'));
    }

    public function down(): void
    {
        Schema::table('rentals', fn (Blueprint $table) => $table->dropColumn('safety_checklist'));
        Schema::table('engins', fn (Blueprint $table) => $table->dropColumn('safety_checklist'));
    }
};
