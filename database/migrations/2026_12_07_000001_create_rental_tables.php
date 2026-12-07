<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Location de véhicules avec chauffeur : annonces, jours bloqués, réservations, états des lieux et versements.
 * Montants en XOF entiers, dates de location bornes incluses.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Égalité sur un entier dans un index GiST : nécessaire aux contraintes d'exclusion de rentals
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        Schema::create('rental_listings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('engin_id')->unique();
            $table->unsignedBigInteger('driver_id')->index();
            $table->unsignedBigInteger('day_price')->nullable();
            $table->unsignedBigInteger('night_price')->nullable();
            $table->unsignedInteger('min_days')->default(1);
            $table->unsignedInteger('max_days')->nullable();
            $table->unsignedInteger('turnaround_days')->default(0);
            $table->string('condition')->nullable()->comment('new, good, used');
            $table->boolean('is_new_verified')->default(false);
            $table->unsignedInteger('mileage_km')->nullable();
            $table->decimal('payload_tonnes', 8, 2)->nullable();
            $table->decimal('bucket_volume_m3', 8, 2)->nullable();
            $table->jsonb('refused_products')->nullable();
            $table->text('refused_products_text')->nullable();
            $table->jsonb('conditions')->nullable();
            $table->text('description')->nullable();
            $table->string('departure_address')->nullable();
            $table->double('departure_latitude')->nullable();
            $table->double('departure_longitude')->nullable();
            $table->string('city')->nullable();
            $table->unsignedInteger('max_distance_km')->nullable();
            $table->string('status')->default('DRAFT')->index();
            // Augmente à chaque modification du chauffeur : le dashboard ne publie que la version relue
            $table->unsignedInteger('revision')->default(1);
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('decision_notified_at')->nullable();
            $table->timestamp('demoted_until')->nullable();
            $table->timestamps();
        });

        // Calculé par la base : toujours en accord avec la latitude et la longitude
        DB::statement('ALTER TABLE rental_listings ADD COLUMN departure_point GEOGRAPHY(POINT, 4326)
            GENERATED ALWAYS AS (ST_SetSRID(ST_MakePoint(departure_longitude, departure_latitude), 4326)::geography) STORED');
        DB::statement('CREATE INDEX rental_listings_departure_point_index ON rental_listings USING GIST (departure_point)');

        Schema::create('rental_listing_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_listing_id')->constrained()->cascadeOnDelete();
            $table->text('url');
            $table->string('position')->comment('front, back, side, interior, bucket');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('rental_unavailabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_listing_id')->constrained()->cascadeOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason')->nullable();
            $table->timestamps();
        });

        Schema::create('rentals', function (Blueprint $table) {
            $table->id();
            $table->string('reference')->unique();
            $table->foreignId('rental_listing_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('engin_id');
            $table->unsignedBigInteger('driver_id');
            $table->unsignedBigInteger('customer_id')->index();
            $table->date('start_date');
            $table->date('end_date');
            $table->date('blocked_until')->comment('Fin de la remise en état, au plus tôt end_date');
            $table->string('shift')->comment('day, night, double');
            $table->unsignedInteger('days');
            $table->string('site_address');
            $table->double('site_latitude');
            $table->double('site_longitude');
            $table->string('site_city')->nullable();
            // Prix et conditions figés à la réservation
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('rental_amount');
            $table->decimal('distance_km', 8, 1);
            $table->unsignedBigInteger('km_price');
            $table->unsignedBigInteger('delivery_amount');
            $table->unsignedBigInteger('total_amount');
            $table->unsignedBigInteger('commission_amount');
            $table->unsignedBigInteger('driver_amount');
            $table->jsonb('conditions_snapshot')->nullable();
            $table->boolean('is_out_of_city')->default(false);
            $table->unsignedBigInteger('driver_expenses_per_day')->nullable();
            $table->string('status')->index();
            $table->timestamp('payment_expires_at');
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->timestamp('respond_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('designated_driver_name')->nullable();
            $table->string('designated_driver_phone')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by')->nullable()->comment('customer, driver, system, admin');
            $table->text('cancel_reason')->nullable();
            $table->unsignedBigInteger('refund_amount')->nullable();
            $table->timestamp('cancel_notified_at')->nullable();
            $table->timestamp('no_show_alerted_at')->nullable();
            $table->timestamps();
        });

        // Deux réservations actives ne se croisent jamais, ni sur le véhicule (remise en état comprise), ni pour le chauffeur
        DB::statement("ALTER TABLE rentals ADD CONSTRAINT rentals_vehicle_no_overlap EXCLUDE USING gist
            (engin_id WITH =, daterange(start_date, blocked_until, '[]') WITH &&) WHERE (status <> 'CANCELLED')");
        DB::statement("ALTER TABLE rentals ADD CONSTRAINT rentals_driver_no_overlap EXCLUDE USING gist
            (driver_id WITH =, daterange(start_date, end_date, '[]') WITH &&) WHERE (status <> 'CANCELLED')");

        Schema::create('rental_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $table->string('kind')->comment('delivery, return');
            $table->text('url');
            $table->timestamps();
        });

        Schema::create('rental_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence')->default(1);
            $table->unsignedBigInteger('driver_id')->index();
            $table->unsignedBigInteger('amount');
            $table->timestamp('due_at');
            $table->string('status')->default('PENDING');
            $table->timestamp('paid_at')->nullable();
            $table->unsignedBigInteger('held_by')->nullable();
            $table->timestamp('held_at')->nullable();
            $table->text('hold_reason')->nullable();
            $table->timestamps();
            $table->unique(['rental_id', 'sequence']);
            $table->index(['status', 'due_at']);
        });

        Schema::create('rental_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $table->string('status');
            $table->string('actor')->comment('customer, driver, system, admin');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['rental_histories', 'rental_payouts', 'rental_photos', 'rentals', 'rental_unavailabilities', 'rental_listing_photos', 'rental_listings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
