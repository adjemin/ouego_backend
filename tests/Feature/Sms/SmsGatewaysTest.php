<?php

namespace Tests\Feature\Sms;

use App\Sms\Exceptions\SmsGatewayException;
use App\Sms\Gateways\DjosendGateway;
use App\Sms\Gateways\OrangeGateway;
use App\Sms\Gateways\TwilioGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Requête envoyée à chaque service, et erreurs rendues sans texte du SMS ni secret. */
class SmsGatewaysTest extends TestCase
{
    use ConfiguresSms;

    private const PHONE = '+2250500000001';

    private const TEXT = 'Votre code OTP est: 482913';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureSms();
    }

    /** @test */
    public function orange_receives_the_sms_and_its_token_is_reused()
    {
        $this->fakeSms();

        $this->assertSame('orange-1', app(OrangeGateway::class)->send(self::PHONE, self::TEXT));
        app(OrangeGateway::class)->send(self::PHONE, self::TEXT);

        // 1 token + 2 SMS
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.orange.com/smsmessaging/v1/outbound/tel%3A%2B2250000/requests'
            && $r->hasHeader('Authorization', 'Bearer jeton')
            && $r['outboundSMSMessageRequest'] === [
                'address' => 'tel:'.self::PHONE,
                'senderAddress' => 'tel:+2250000',
                'senderName' => 'OUEGO',
                'outboundSMSTextMessage' => ['message' => self::TEXT],
            ]);
    }

    /** @test */
    public function an_orange_token_refused_early_is_renewed_once()
    {
        $this->fakeSms(['orange' => Http::sequence()->push([], 401)->push([], 201)]);
        app(OrangeGateway::class)->send(self::PHONE, self::TEXT);
        Http::assertSentCount(4);
    }

    /** @test */
    public function an_orange_token_refused_twice_is_an_error()
    {
        $this->fakeSms(['orange' => Http::response(['code' => 42, 'message' => 'Expired credentials'], 401)]);
        $this->assertStringContainsString('HTTP 401 42', $this->failure(OrangeGateway::class));
        Http::assertSentCount(4);
    }

    /** @test */
    public function twilio_receives_the_sms()
    {
        $this->fakeSms();

        $this->assertSame('SM1', app(TwilioGateway::class)->send(self::PHONE, self::TEXT));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC-test/Messages.json'
            && $r->isForm()
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('AC-test:twilio-secret'))
            && $r->data() === ['To' => self::PHONE, 'Body' => self::TEXT, 'From' => 'OUEGO']);
    }

    /** @test */
    public function twilio_accepts_a_messaging_service_as_sender()
    {
        config(['sms.providers.twilio.from' => $service = 'MG'.str_repeat('a', 32)]);
        $this->fakeSms();

        app(TwilioGateway::class)->send(self::PHONE, self::TEXT);

        Http::assertSent(fn (Request $r) => $r['MessagingServiceSid'] === $service && ! isset($r['From']));
    }

    /** @test */
    public function twilio_accepts_an_api_key_instead_of_the_auth_token()
    {
        config([
            'sms.providers.twilio.auth_token' => null,
            'sms.providers.twilio.api_key' => 'SK-test',
            'sms.providers.twilio.api_secret' => 'cle-secrete',
        ]);
        $this->fakeSms();

        $this->assertTrue(app(TwilioGateway::class)->isConfigured());
        app(TwilioGateway::class)->send(self::PHONE, self::TEXT);

        // Le compte reste dans l'URL, la clé sert à s'identifier
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/Accounts/AC-test/')
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('SK-test:cle-secrete')));

        config(['sms.providers.twilio.api_secret' => null]);
        $this->assertFalse(app(TwilioGateway::class)->isConfigured());
    }

    /** @test */
    public function djosend_receives_the_sms()
    {
        config(['sms.providers.djosend.sender_name_id' => 'uuid-expediteur']);
        $this->fakeSms();

        $this->assertSame('djosend-1', app(DjosendGateway::class)->send(self::PHONE, self::TEXT));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.djosend.com/api/v1/messages'
            && $r->hasHeader('x-api-key', 'djosend-secret')
            && $r->hasHeader('Idempotency-Key')
            && $r->data() === ['channel' => 'sms', 'to' => self::PHONE, 'body' => self::TEXT, 'senderNameId' => 'uuid-expediteur']);
    }

    public static function refusals(): array
    {
        return [
            'orange' => [OrangeGateway::class, 'orange', ['requestError' => ['serviceException' => ['messageId' => 'SVC0004', 'text' => 'Refus : '.self::TEXT]]], 'HTTP 400 SVC0004'],
            'twilio' => [TwilioGateway::class, 'twilio', ['code' => 21211, 'message' => 'Le code 482913 pour '.self::PHONE], 'HTTP 400 21211'],
            'djosend' => [DjosendGateway::class, 'djosend', ['message' => ['body : '.self::TEXT]], 'HTTP 400'],
        ];
    }

    /**
     * @test
     *
     * @dataProvider refusals
     */
    public function a_refusal_is_explained_without_the_text_or_the_number(string $class, string $service, array $body, string $expected)
    {
        $this->fakeSms([$service => Http::response($body, 400)]);

        $error = $this->failure($class);

        $this->assertStringStartsWith($expected, $error);
        $this->assertStringNotContainsString('482913', $error);
        $this->assertStringNotContainsString('0500000001', $error);
    }

    /**
     * @test
     *
     * @dataProvider refusals
     */
    public function a_timeout_does_not_reveal_the_account(string $class, string $service)
    {
        $this->fakeSms([$service => fn () => throw new ConnectionException('cURL 28 https://x/AC-test')]);
        $this->assertSame('Pas de réponse du service (délai dépassé ou réseau)', $this->failure($class));
    }

    /**
     * @test
     *
     * @dataProvider refusals
     */
    public function a_service_without_credentials_is_not_configured(string $class, string $service)
    {
        $this->assertTrue(app($class)->isConfigured());
        config(["sms.providers.{$service}" => []]);
        $this->assertFalse(app($class)->isConfigured());
    }

    private function failure(string $class): string
    {
        try {
            app($class)->send(self::PHONE, self::TEXT);
        } catch (SmsGatewayException $e) {
            return $e->getMessage();
        }
        $this->fail('Une erreur était attendue');
    }
}
