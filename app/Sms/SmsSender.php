<?php

namespace App\Sms;

use App\Models\SmsMessage;
use App\Models\SmsProvider;
use App\Models\SmsRoute;
use App\Sms\Contracts\SmsGateway;
use App\Sms\Exceptions\SmsGatewayException;
use App\Sms\Exceptions\SmsNotSent;
use Illuminate\Support\Facades\Log;

/**
 * Envoie un SMS par le service choisi pour le réseau du destinataire, puis par le service par défaut
 * si le premier est inactif, non configuré ou en échec. Chaque envoi est enregistré, sans son texte.
 */
class SmsSender
{
    /** @throws SmsNotSent si aucun service n'a accepté le SMS */
    public function send(string $phone, string $message, string $kind = SmsMessage::KIND_NOTIFICATION): SmsMessage
    {
        $sms = SmsMessage::create([
            'kind' => $kind,
            'phone' => $phone,
            'status' => SmsMessage::STATUS_SENDING,
        ]);
        $this->deliver($sms, $message);

        return $sms;
    }

    /**
     * Envoie un SMS déjà enregistré.
     *
     * @throws SmsNotSent si aucun service n'a accepté le SMS
     */
    public function deliver(SmsMessage $sms, string $message): void
    {
        $phone = SmsNetwork::normalize($sms->phone);
        $network = SmsNetwork::of($phone);
        $sms->fill(['phone' => $phone, 'network' => $network]);
        $attempts = [];

        foreach ($this->gatewaysFor($network) as $gateway) {
            try {
                $id = $gateway->send($phone, $message);
            } catch (\Throwable $e) {
                // Une erreur imprévue peut contenir le texte du SMS : seul son type est gardé
                $error = $e instanceof SmsGatewayException ? $e->getMessage() : 'Erreur inattendue : '.$e::class;
                $attempts[] = $this->attempt($gateway, 'failed', $error);
                Log::warning('SMS refusé par un service', ['sms' => $sms->id, 'service' => $gateway->code(), 'erreur' => $error]);

                continue;
            }

            $attempts[] = $this->attempt($gateway, 'accepted');
            $sms->update([
                'status' => SmsMessage::STATUS_SENT,
                'provider_code' => $gateway->code(),
                'provider_message_id' => $id,
                'attempts' => $attempts,
                'body' => null,
            ]);

            return;
        }

        $sms->update(['status' => SmsMessage::STATUS_FAILED, 'attempts' => $attempts, 'body' => null]);
        Log::error('SMS non envoyé', ['sms' => $sms->id, 'reseau' => $network, 'essais' => count($attempts)]);

        throw new SmsNotSent($attempts === [] ? 'Aucun service SMS disponible' : 'Aucun service SMS n\'a accepté l\'envoi');
    }

    /** @return SmsGateway[] tous les services connus de l'API */
    public function gateways(): array
    {
        return array_map(fn (array $provider) => app($provider['class']), config('sms.providers'));
    }

    /** @return SmsGateway[] service du réseau puis service par défaut, s'ils sont utilisables */
    private function gatewaysFor(?string $network): array
    {
        $active = SmsProvider::where('is_active', true)->get();
        $codes = [
            $network === null ? null : SmsRoute::where('network', $network)->value('provider_code'),
            $active->firstWhere('is_default', true)?->code,
        ];

        $gateways = $this->gateways();

        return collect($codes)
            ->filter()
            ->unique()
            ->filter(fn (string $code) => $active->contains('code', $code))
            ->map(fn (string $code) => $gateways[$code] ?? null)
            ->filter(fn (?SmsGateway $gateway) => $gateway?->isConfigured())
            ->values()
            ->all();
    }

    private function attempt(SmsGateway $gateway, string $result, ?string $error = null): array
    {
        return ['provider' => $gateway->code(), 'result' => $result, 'error' => $error, 'at' => now()->toIso8601String()];
    }
}
