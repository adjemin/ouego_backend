<?php

namespace App\Sms\Gateways;

use Illuminate\Support\Facades\Http;

/** API Messages de Twilio. */
class TwilioGateway extends HttpSmsGateway
{
    public function code(): string
    {
        return 'twilio';
    }

    public function isConfigured(): bool
    {
        return $this->hasConfig('account_sid', 'from')
            && ($this->hasConfig('auth_token') || $this->usesApiKey());
    }

    public function send(string $phone, string $message): ?string
    {
        $sid = $this->config('account_sid');
        $from = $this->config('from');
        [$user, $password] = $this->usesApiKey()
            ? [$this->config('api_key'), $this->config('api_secret')]
            : [$sid, $this->config('auth_token')];

        $response = $this->call(fn () => Http::asForm()
            ->withBasicAuth($user, $password)
            ->timeout(config('sms.timeout'))
            ->post($this->config('base_url')."/Accounts/{$sid}/Messages.json", [
                'To' => $phone,
                'Body' => $message,
                (str_starts_with($from, 'MG') && strlen($from) === 34 ? 'MessagingServiceSid' : 'From') => $from,
            ]));

        if (! $response->successful()) {
            throw $this->refused($response, $message, $response->json('code'), $response->json('message'));
        }

        return $response->json('sid');
    }

    /** Clé d'API (SK…), conseillée par Twilio car révocable sans changer le token du compte. */
    private function usesApiKey(): bool
    {
        return $this->hasConfig('api_key', 'api_secret');
    }
}
