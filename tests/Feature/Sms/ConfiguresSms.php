<?php

namespace Tests\Feature\Sms;

use App\Models\SmsProvider;
use App\Models\SmsRoute;
use Illuminate\Support\Facades\Http;

/** Services SMS avec de faux identifiants ; tout appel HTTP non simulé est refusé. */
trait ConfiguresSms
{
    protected function configureSms(): void
    {
        Http::preventStrayRequests();
        config([
            'sms.providers.orange.client_id' => 'orange-id',
            'sms.providers.orange.secret' => 'orange-secret',
            'sms.providers.orange.sender_phone_number' => '+2250000',
            'sms.providers.orange.sender_name' => 'OUEGO',
            'sms.providers.twilio.account_sid' => 'AC-test',
            'sms.providers.twilio.auth_token' => 'twilio-secret',
            'sms.providers.twilio.from' => 'OUEGO',
            'sms.providers.djosend.api_key' => 'djosend-secret',
            'sms.providers.djosend.sender_name_id' => null,
        ]);
    }

    /** @param array<string, mixed> $overrides réponses par service : orange, twilio, djosend */
    protected function fakeSms(array $overrides = []): void
    {
        Http::fake([
            'api.orange.com/oauth/*' => Http::response(['access_token' => 'jeton', 'expires_in' => 3600]),
            'api.orange.com/smsmessaging/*' => $overrides['orange'] ?? Http::response(['outboundSMSMessageRequest' => ['resourceURL' => 'https://api.orange.com/x/requests/orange-1']], 201),
            'api.twilio.com/*' => $overrides['twilio'] ?? Http::response(['sid' => 'SM1', 'status' => 'queued'], 201),
            'api.djosend.com/*' => $overrides['djosend'] ?? Http::response(['success' => true, 'data' => ['id' => 'djosend-1', 'status' => 'queued']], 202),
        ]);
    }

    /** Active des services ; le premier devient le service par défaut. */
    protected function activate(string ...$codes): void
    {
        SmsProvider::query()->update(['is_active' => false, 'is_default' => false]);
        SmsProvider::whereIn('code', $codes)->update(['is_active' => true]);
        SmsProvider::where('code', $codes[0] ?? null)->update(['is_default' => true]);
    }

    protected function route(string $network, ?string $provider): void
    {
        SmsRoute::where('network', $network)->update(['provider_code' => $provider]);
    }
}
