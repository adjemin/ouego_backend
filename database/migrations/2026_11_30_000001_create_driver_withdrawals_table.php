<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demandes de retrait du solde chauffeur, validées par un admin puis envoyées par l'opérateur de paiement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_withdrawals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('driver_id')->index();
            $table->unsignedBigInteger('transaction_id')->nullable()->index();
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('fee_amount')->default(0);
            $table->unsignedBigInteger('net_amount');
            $table->string('currency_code')->default('XOF');
            $table->string('payment_method');
            $table->string('recipient_phone');
            $table->string('status')->index();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('provider')->nullable();
            $table->string('reference')->unique();
            $table->unsignedInteger('transfer_sequence')->default(1);
            $table->string('provider_transfer_id')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('balance_released_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('approved_notified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_withdrawals');
    }
};
