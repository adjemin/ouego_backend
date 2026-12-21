<?php

namespace Tests\Feature\Sms;

use App\Models\SmsMessage;
use App\Models\SmsProvider;
use App\Models\SmsRoute;
use App\Sms\Exceptions\SmsNotSent;
use App\Sms\SmsNetwork;
use App\Sms\SmsSender;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Choix du service selon le réseau, repli sur le service par défaut et historique. */
class SmsSenderTest extends TestCase
{
    use ConfiguresSms;

    private const MTN = '+2250500000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureSms();
    }

    /** @test */
    public function orange_alone_is_active_after_the_migration()
    {
        $this->assertSame(['orange'], SmsProvider::where('is_active', true)->pluck('code')->all());
        $this->assertSame('orange', SmsProvider::where('is_default', true)->sole()->code);
        $this->assertEqualsCanonicalizing(['orange', 'mtn', 'moov'], SmsRoute::whereNull('provider_code')->pluck('network')->all());
    }

    /** @test */
    public function two_default_services_are_impossible()
    {
        $this->expectException(QueryException::class);
        SmsProvider::where('code', 'twilio')->update(['is_default' => true]);
    }

    public static function phones(): array
    {
        return [
            'orange' => ['+2250700000001', '+2250700000001', 'orange'],
            'mtn sans +' => ['2250500000001', '+2250500000001', 'mtn'],
            'moov local' => ['01 00 00 00 01', '+2250100000001', 'moov'],
            'local avec +' => ['+0700000001', '+2250700000001', 'orange'],
            'indicatif 00225' => ['002250700000001', '+2250700000001', 'orange'],
            'fixe' => ['+2252700000001', '+2252700000001', null],
            'français' => ['+33612345678', '+33612345678', null],
            'français en 00' => ['0033612345678', '+33612345678', null],
        ];
    }

    /**
     * @test
     *
     * @dataProvider phones
     */
    public function the_network_comes_from_the_prefix(string $raw, string $phone, ?string $network)
    {
        $this->assertSame($phone, SmsNetwork::normalize($raw));
        $this->assertSame($network, SmsNetwork::of($phone));
    }

    /** @test */
    public function each_network_uses_its_own_service()
    {
        $this->fakeSms();
        $this->activate('djosend', 'orange', 'twilio');
        $this->route('orange', 'orange');
        $this->route('mtn', 'twilio');

        $this->assertSame('orange', $this->send('+2250700000001')->provider_code);
        $this->assertSame('twilio', $this->send(self::MTN)->provider_code);
        // Moov n'a pas de service choisi, le numéro français pas de réseau : service par défaut
        $this->assertSame('djosend', $this->send('+2250100000001')->provider_code);
        $this->assertSame('djosend', $this->send('+33612345678')->provider_code);
    }

    /** @test */
    public function a_sent_sms_is_recorded_without_its_text()
    {
        $this->fakeSms();
        $this->activate('djosend');

        $sms = app(SmsSender::class)->send('2250500000001', 'Votre code OTP est: 482913', SmsMessage::KIND_OTP)->fresh();

        $this->assertSame(['otp', self::MTN, 'mtn', 'sent', 'djosend', 'djosend-1'], [
            $sms->kind, $sms->phone, $sms->network, $sms->status, $sms->provider_code, $sms->provider_message_id,
        ]);
        $this->assertSame('accepted', $sms->attempts[0]['result']);
        $this->assertStringNotContainsString('482913', json_encode($sms->getAttributes()));
    }

    /** @test */
    public function the_default_service_takes_over_after_a_failure()
    {
        $this->fakeSms(['twilio' => Http::response(['code' => 21408, 'message' => 'Région non activée'], 400)]);
        $this->activate('djosend', 'twilio');
        $this->route('mtn', 'twilio');

        $sms = $this->send(self::MTN);

        $this->assertSame('djosend', $sms->provider_code);
        $this->assertSame(['twilio', 'djosend'], array_column($sms->attempts, 'provider'));
        $this->assertSame('HTTP 400 21408 : Région non activée', $sms->attempts[0]['error']);
    }

    /** @test */
    public function a_disabled_or_unconfigured_service_is_skipped()
    {
        $this->fakeSms();
        $this->activate('djosend');
        $this->route('mtn', 'twilio');
        $this->assertSame(['djosend'], array_column($this->send(self::MTN)->attempts, 'provider'));

        $this->activate('djosend', 'twilio');
        config(['sms.providers.twilio.auth_token' => null]);
        $this->assertSame(['djosend'], array_column($this->send(self::MTN)->attempts, 'provider'));
    }

    /** @test */
    public function a_failing_default_service_is_tried_only_once()
    {
        $this->fakeSms(['djosend' => Http::response([], 500)]);
        $this->activate('djosend');
        $this->route('mtn', 'djosend');

        $this->assertNotSent();

        $sms = SmsMessage::sole();
        $this->assertSame('failed', $sms->status);
        $this->assertNull($sms->provider_code);
        Http::assertSentCount(1);
    }

    /** @test */
    public function no_available_service_is_a_failure()
    {
        $this->activate();
        $this->assertNotSent();
        $this->assertSame([], SmsMessage::sole()->attempts);
    }

    /** @test */
    public function an_unexpected_error_does_not_reveal_the_text()
    {
        $this->fakeSms(['djosend' => fn (Request $r) => throw new \RuntimeException($r['body'])]);
        $this->activate('djosend');

        $this->assertNotSent();

        $this->assertSame('Erreur inattendue : RuntimeException', SmsMessage::sole()->attempts[0]['error']);
    }

    private function send(string $phone): SmsMessage
    {
        return app(SmsSender::class)->send($phone, 'Bonjour');
    }

    private function assertNotSent(): void
    {
        try {
            $this->send(self::MTN);
        } catch (SmsNotSent) {
            return;
        }
        $this->fail('SmsNotSent était attendue');
    }
}
