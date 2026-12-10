<?php

use App\Rentals\RentalPeriodBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étape 2 : échéancier par périodes de 7 jours, prolongations, demandes d'arrêt et politiques d'annulation.
 * Chaque réservation existante reçoit une période 1 qui reprend ses montants, sa facture, son paiement et son versement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedInteger('days');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('rental_amount');
            $table->unsignedBigInteger('delivery_amount')->default(0)->comment('Période 1 seulement');
            $table->unsignedBigInteger('commission_amount')->default(0)->comment('Période 1 seulement');
            $table->unsignedBigInteger('amount')->comment('Payé par le client : location + livraison');
            $table->timestamp('due_at')->comment('Date limite de paiement');
            $table->string('status')->default('UNPAID')->comment('UNPAID, PAID, CANCELLED');
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('refund_amount')->default(0)->comment('Dû au client sur ce paiement');
            $table->timestamp('reminded_72h_at')->nullable();
            $table->timestamp('reminded_24h_at')->nullable();
            $table->timestamps();
            $table->unique(['rental_id', 'sequence']);
            $table->index(['status', 'due_at']);
        });

        Schema::create('rental_extensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $table->date('previous_end_date');
            $table->date('new_end_date');
            $table->unsignedInteger('days');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('amount');
            $table->string('status')->default('PENDING')->index()->comment('PENDING, ACCEPTED, REFUSED, EXPIRED, CANCELLED');
            $table->timestamp('respond_by');
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
        });

        Schema::create('rental_stop_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $table->string('requested_by')->comment('driver, admin');
            $table->unsignedBigInteger('requester_id')->nullable();
            $table->text('reason');
            $table->string('status')->default('PENDING')->index()->comment('PENDING, APPROVED, REFUSED, WITHDRAWN');
            $table->boolean('apply_penalty')->default(true);
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamp('applied_at')->nullable()->comment('Décision appliquée et notifiée par l\'API');
            $table->timestamps();
        });

        Schema::table('rentals', function (Blueprint $table) {
            $table->string('cancellation_policy')->default('standard');
            $table->date('stop_day')->nullable()->comment('Dernier jour utilisé après un arrêt');
            $table->timestamp('stopped_at')->nullable();
            $table->string('stopped_by')->nullable()->comment('customer, driver, admin');
            $table->text('stop_reason')->nullable();
        });
        Schema::table('rental_listings', fn (Blueprint $table) => $table->string('cancellation_policy')->default('standard'));
        Schema::table('rental_payouts', fn (Blueprint $table) => $table->unsignedBigInteger('rental_period_id')->nullable()->unique());
        Schema::table('invoices', fn (Blueprint $table) => $table->unsignedBigInteger('rental_period_id')->nullable()->index());

        app(RentalPeriodBackfill::class)->run();
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('rental_period_id'));
        Schema::table('rental_payouts', fn (Blueprint $table) => $table->dropColumn('rental_period_id'));
        Schema::table('rental_listings', fn (Blueprint $table) => $table->dropColumn('cancellation_policy'));
        Schema::table('rentals', fn (Blueprint $table) => $table->dropColumn(['cancellation_policy', 'stop_day', 'stopped_at', 'stopped_by', 'stop_reason']));
        Schema::dropIfExists('rental_stop_requests');
        Schema::dropIfExists('rental_extensions');
        Schema::dropIfExists('rental_periods');
    }
};
