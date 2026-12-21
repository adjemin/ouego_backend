<?php

namespace Tests\Feature\Sms;

use App\Jobs\ProcessSmsOutbox;
use App\Jobs\SendPendingSms;
use App\Jobs\SendSms;
use App\Models\SmsMessage;
use App\Models\SmsProvider;
use App\Sms\SmsSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** SMS déposés par le dashboard, alertes en file et entretien de l'historique. */
class SmsOutboxTest extends TestCase
{
    use ConfiguresSms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureSms();
        $this->activate('djosend');
    }

    /** @test */
    public function a_dashboard_sms_is_sent_then_its_text_is_erased()
    {
        $this->fakeSms();
        $sms = $this->sms();

        ProcessSmsOutbox::dispatchSync();

        $sms->refresh();
        $this->assertSame(['sent', 'djosend', 'mtn', '+2250500000001', null], [$sms->status, $sms->provider_code, $sms->network, $sms->phone, $sms->body]);
        Http::assertSent(fn (Request $r) => $r['body'] === 'Compte crédité');
    }

    /** @test */
    public function a_dashboard_sms_is_sent_only_once()
    {
        $this->fakeSms();
        $sms = $this->sms();

        (new SendPendingSms($sms->id))->handle(app(SmsSender::class));
        (new SendPendingSms($sms->id))->handle(app(SmsSender::class));

        Http::assertSentCount(1);
    }

    /** @test */
    public function a_failed_dashboard_sms_is_recorded_and_not_retried()
    {
        $this->fakeSms(['djosend' => Http::response([], 500)]);
        $sms = $this->sms();

        ProcessSmsOutbox::dispatchSync();
        ProcessSmsOutbox::dispatchSync();

        $this->assertSame('failed', $sms->fresh()->status);
        $this->assertNull($sms->fresh()->body);
        Http::assertSentCount(1);
    }

    /** @test */
    public function an_interrupted_sms_fails_after_ten_minutes_without_being_resent()
    {
        $old = $this->sms(['status' => 'sending', 'updated_at' => now()->subMinutes(11)]);
        $current = $this->sms(['status' => 'sending']);

        ProcessSmsOutbox::dispatchSync();

        $this->assertSame('failed', $old->fresh()->status);
        $this->assertNull($old->fresh()->body);
        $this->assertSame('sending', $current->fresh()->status);
        Http::assertNothingSent();
    }

    /** @test */
    public function the_history_is_deleted_after_ninety_days()
    {
        $old = $this->sms(['status' => 'sent', 'created_at' => now()->subDays(91)]);
        $recent = $this->sms(['status' => 'sent', 'created_at' => now()->subDays(89)]);

        ProcessSmsOutbox::dispatchSync();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    /** @test */
    public function the_worker_reports_which_services_have_credentials()
    {
        config(['sms.providers.twilio.auth_token' => null]);

        ProcessSmsOutbox::dispatchSync();

        $this->assertEqualsCanonicalizing(['orange', 'djosend'], SmsProvider::where('is_configured', true)->pluck('code')->all());
        $this->assertSame(0, SmsProvider::whereNull('checked_at')->count());
    }

    /** @test */
    public function an_alert_that_fails_does_not_break_the_queue()
    {
        $this->fakeSms(['djosend' => Http::response([], 500)]);

        SendSms::dispatchSync('+2250500000001', 'OUEGO: nouvelle demande');

        $sms = SmsMessage::sole();
        $this->assertSame(['notification', 'failed'], [$sms->kind, $sms->status]);
    }

    private function sms(array $attributes = []): SmsMessage
    {
        $sms = new SmsMessage;
        $sms->forceFill($attributes + [
            'kind' => 'dashboard', 'phone' => '+2250500000001', 'status' => 'pending', 'body' => 'Compte crédité',
        ])->save();

        return $sms;
    }
}
