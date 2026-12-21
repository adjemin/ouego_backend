<?php

namespace App\Jobs;

use App\Models\SmsMessage;
use App\Sms\Exceptions\SmsNotSent;
use App\Sms\SmsSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Envoie un SMS déposé par le dashboard. La ligne est prise une seule fois, même par deux workers. */
class SendPendingSms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    public function __construct(public int $smsId) {}

    public function handle(SmsSender $sender): void
    {
        $taken = SmsMessage::whereKey($this->smsId)
            ->where('status', SmsMessage::STATUS_PENDING)
            ->update(['status' => SmsMessage::STATUS_SENDING]);
        if ($taken === 0) {
            return;
        }

        $sms = SmsMessage::findOrFail($this->smsId);
        try {
            $sender->deliver($sms, (string) $sms->body);
        } catch (SmsNotSent) {
            // Échec déjà enregistré dans sms_messages et dans les logs
        }
    }
}
