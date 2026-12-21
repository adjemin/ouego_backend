<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SMS multi-services : services d'envoi, service choisi pour chaque réseau et historique des envois.
 * Au départ, Orange reste le seul service actif : rien ne change avant un réglage dans le dashboard.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_providers', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique()->comment('orange, twilio, djosend');
            $table->boolean('is_active')->default(false);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_configured')->default(false)->comment('Identifiants présents, constaté par le worker');
            $table->timestamp('checked_at')->nullable()->comment('Dernier constat du worker');
            $table->timestamps();
        });
        // Un seul service par défaut
        DB::statement('CREATE UNIQUE INDEX sms_providers_single_default ON sms_providers (is_default) WHERE is_default');

        Schema::create('sms_routes', function (Blueprint $table) {
            $table->id();
            $table->string('network')->unique()->comment('orange, mtn, moov');
            $table->string('provider_code')->nullable()->comment('Vide : service par défaut');
            $table->timestamps();
        });

        Schema::create('sms_messages', function (Blueprint $table) {
            $table->id();
            $table->string('kind')->comment('otp, notification, dashboard');
            $table->string('phone')->index();
            $table->string('network')->nullable()->comment('Vide : réseau inconnu ou numéro étranger');
            $table->string('status')->comment('pending, sending, sent (accepté par le service), failed');
            $table->string('provider_code')->nullable()->comment('Service qui a accepté le SMS');
            $table->string('provider_message_id')->nullable();
            $table->jsonb('attempts')->nullable();
            $table->text('body')->nullable()->comment('SMS du dashboard en attente seulement, effacé après envoi');
            $table->timestamps();
            $table->index(['status', 'updated_at']);
            $table->index('created_at');
        });

        $now = now();
        DB::table('sms_providers')->insert(array_map(fn (string $code) => [
            'code' => $code,
            'is_active' => $code === 'orange',
            'is_default' => $code === 'orange',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['orange', 'twilio', 'djosend']));
        DB::table('sms_routes')->insert(array_map(
            fn (string $network) => ['network' => $network, 'created_at' => $now, 'updated_at' => $now],
            ['orange', 'mtn', 'moov']
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
        Schema::dropIfExists('sms_routes');
        Schema::dropIfExists('sms_providers');
    }
};
