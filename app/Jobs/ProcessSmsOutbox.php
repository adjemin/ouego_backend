<?php

namespace App\Jobs;

use App\Models\SmsMessage;
use App\Models\SmsProvider;
use App\Sms\SmsSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Chaque minute, dans le worker : envoie les SMS déposés par le dashboard, lui indique quels services
 * ont leurs identifiants et entretient l'historique.
 */
class ProcessSmsOutbox implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const STALE_MINUTES = 10;

    public $tries = 1;

    public function handle(SmsSender $sender): void
    {
        foreach ($sender->gateways() as $code => $gateway) {
            SmsProvider::where('code', $code)->update(['is_configured' => $gateway->isConfigured(), 'checked_at' => now()]);
        }

        // Envoi interrompu : le SMS est peut-être parti, il n'est donc pas renvoyé
        SmsMessage::where('status', SmsMessage::STATUS_SENDING)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => SmsMessage::STATUS_FAILED, 'body' => null]);

        SmsMessage::where('created_at', '<', now()->subDays(config('sms.retention_days')))->delete();

        SmsMessage::where('status', SmsMessage::STATUS_PENDING)->orderBy('id')->limit(100)->pluck('id')
            ->each(fn (int $id) => SendPendingSms::dispatch($id));
    }
}
