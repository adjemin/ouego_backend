<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rentals', fn (Blueprint $table) => $table->string('start_time', 5)->nullable()
            ->comment("Ouverture du chantier (HH:MM), choisie par le client. Vide : réservation antérieure, horaires dans conditions_snapshot"));
        Schema::table('rental_listings', function (Blueprint $table) {
            $table->text('video_url')->nullable();
            $table->unsignedSmallInteger('video_duration_seconds')->nullable()->comment('30 au plus');
        });
    }

    public function down(): void
    {
        Schema::table('rental_listings', fn (Blueprint $table) => $table->dropColumn(['video_url', 'video_duration_seconds']));
        Schema::table('rentals', fn (Blueprint $table) => $table->dropColumn('start_time'));
    }
};
