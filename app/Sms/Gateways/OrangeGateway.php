<?php

namespace App\Sms\Gateways;

use App\Sms\Exceptions\SmsGatewayException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** API SMS d'Orange. Elle n'atteint que les numéros du réseau Orange. */
class OrangeGateway extends HttpSmsGateway
{
    private const TOKEN_TIMEOUT = 4;

    public function code(): string
    {
        return 'orange';
    }

    public function isConfigured(): bool
    {
        return $this->hasConfig('client_id', 'secret', 'sender_phone_number');
    }

    public function send(string $phone, string $message): ?string
    {
        $deadline = microtime(true) + config('sms.timeout');

        $response = $this->post($this->token(), $phone, $message, $deadline);
        if ($response->status() === 401) {
            // Token refusé avant son expiration annoncée : un seul nouvel essai avec un token neuf
            Cache::forget($this->cacheKey());
            $response = $this->post($this->token(), $phone, $message, $deadline);
        }

        if (! $response->successful()) {
            $error = $response->json('requestError.serviceException') ?? $response->json('requestError.policyException') ?? [];

            throw $this->refused(
                $response,
                $message,
                $error['messageId'] ?? $response->json('code'),
                $error['text'] ?? $response->json('description') ?? $response->json('message'),
            );
        }

        // L'identifiant est la dernière partie de l'URL de la ressource créée
        $url = $response->json('outboundSMSMessageRequest.resourceURL');

        return is_string($url) ? basename($url) : null;
    }

    private function post(string $token, string $phone, string $message, float $deadline): Response
    {
        $sender = 'tel:'.$this->config('sender_phone_number');

        return $this->call(fn () => Http::withToken($token)
            ->timeout(max(1, (int) ceil($deadline - microtime(true))))
            ->acceptJson()
            ->post($this->config('base_url').'/smsmessaging/v1/outbound/'.urlencode($sender).'/requests', [
                'outboundSMSMessageRequest' => [
                    'address' => 'tel:'.$phone,
                    'senderAddress' => $sender,
                    'senderName' => $this->config('sender_name'),
                    'outboundSMSTextMessage' => ['message' => $message],
                ],
            ]));
    }

    private function token(): string
    {
        $token = Cache::get($this->cacheKey());
        if (is_string($token)) {
            return $token;
        }

        $response = $this->call(fn () => Http::asForm()
            ->withBasicAuth($this->config('client_id'), $this->config('secret'))
            ->timeout(self::TOKEN_TIMEOUT)
            ->post($this->config('base_url').'/oauth/v3/token', ['grant_type' => 'client_credentials']));

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token)) {
            throw new SmsGatewayException('Identification refusée (HTTP '.$response->status().')');
        }

        // Marge d'une minute avant l'expiration annoncée
        Cache::put($this->cacheKey(), $token, max(1, (int) $response->json('expires_in', 3600) - 60));

        return $token;
    }

    private function cacheKey(): string
    {
        return 'sms.orange.token.'.sha1($this->config('client_id').'|'.$this->config('secret'));
    }
}
