<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rappel envoyé au chauffeur le premier jour s'il n'a pas déclaré la livraison. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rentals', fn (Blueprint $table) => $table->timestamp('delivery_reminded_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('rentals', fn (Blueprint $table) => $table->dropColumn('delivery_reminded_at'));
    }
};
