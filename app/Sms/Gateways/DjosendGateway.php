<?php

namespace App\Sms\Gateways;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Djosend (https://docs.djosend.com). Une réponse 202 met le SMS en file : elle ne prouve pas sa livraison. */
class DjosendGateway extends HttpSmsGateway
{
    public function code(): string
    {
        return 'djosend';
    }

    public function isConfigured(): bool
    {
        return $this->hasConfig('api_key');
    }

    public function send(string $phone, string $message): ?string
    {
        $response = $this->call(fn () => Http::withHeaders([
            'x-api-key' => $this->config('api_key'),
            'Idempotency-Key' => (string) Str::uuid(),
        ])
            ->timeout(config('sms.timeout'))
            ->acceptJson()
            ->post($this->config('base_url').'/messages', array_filter([
                'channel' => 'sms',
                'to' => $phone,
                'body' => $message,
                'senderNameId' => $this->config('sender_name_id'),
            ])));

        if (! $response->successful() || $response->json('data.status') === 'failed') {
            throw $this->refused($response, $message, null, $response->json('message'));
        }

        return $response->json('data.id');
    }
}
