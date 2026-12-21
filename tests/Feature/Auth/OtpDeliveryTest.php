<?php

namespace Tests\Feature\Auth;

use App\Models\SmsMessage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Sms\ConfiguresSms;
use Tests\TestCase;

/** L'app n'annonce « OTP envoyé » que si un service a accepté le SMS. */
class OtpDeliveryTest extends TestCase
{
    use ConfiguresSms;

    private const PHONE = '2250500000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureSms();
    }

    public static function apps(): array
    {
        return ['client' => ['customers', 'customer_o_t_ps'], 'chauffeur' => ['drivers', 'driver_otps']];
    }

    /**
     * @test
     *
     * @dataProvider apps
     */
    public function the_code_goes_through_the_service_of_the_network(string $app, string $table)
    {
        $this->fakeSms();
        $this->activate('orange', 'djosend');
        $this->route('mtn', 'djosend');

        $this->postJson("api/v1/{$app}/send-otp", ['phone' => self::PHONE])
            ->assertOk()->assertJsonPath('message', 'OTP envoyé avec succès');

        $otp = \DB::table($table)->where('phone', self::PHONE)->value('otp');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['to'] === '+'.self::PHONE && $r['body'] === "Votre code OTP est: {$otp}");
        $this->assertSame('otp', SmsMessage::sole()->kind);
    }

    /**
     * @test
     *
     * @dataProvider apps
     */
    public function a_code_that_could_not_be_sent_is_an_error(string $app, string $table)
    {
        $logs = [];
        Log::listen(function ($log) use (&$logs) {
            $logs[] = json_encode([$log->message, $log->context]);
        });
        $this->fakeSms(['djosend' => fn (Request $r) => Http::response(['message' => $r['body']], 500)]);
        $this->activate('djosend');

        $this->postJson("api/v1/{$app}/send-otp", ['phone' => self::PHONE])
            ->assertStatus(503)
            ->assertJson(['success' => false, 'message' => "Impossible d'envoyer le code, veuillez réessayer"]);

        $otp = \DB::table($table)->where('phone', self::PHONE)->value('otp');
        $this->assertNotEmpty($logs);
        $this->assertStringNotContainsString($otp, implode($logs));
        $this->assertStringNotContainsString($otp, json_encode(SmsMessage::sole()->attempts));
    }

    /**
     * @test
     *
     * @dataProvider apps
     */
    public function a_test_phone_never_sends_an_sms(string $app)
    {
        config(['otp.test_phones' => [self::PHONE]]);

        $this->postJson("api/v1/{$app}/send-otp", ['phone' => self::PHONE])->assertOk();

        Http::assertNothingSent();
        $this->assertSame(0, SmsMessage::count());
    }
}
