<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Une facture de location a order_source = 'rentals' et order_id vide : aucune requête sur les commandes ne la voit.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['invoices', 'transactions'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->unsignedBigInteger('rental_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        foreach (['invoices', 'transactions'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('rental_id'));
        }
    }
};
