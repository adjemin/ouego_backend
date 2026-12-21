<?php

namespace App\Jobs;

use App\Sms\Exceptions\SmsNotSent;
use App\Sms\SmsSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Envoie un SMS hors de la requête HTTP : un service peut mettre 10 s à répondre.
 * SmsSender essaie déjà le service par défaut et enregistre l'échec, d'où une seule tentative.
 */
class SendSms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    public function __construct(
        public string $phoneNumber,
        public string $message,
    ) {}

    public function handle(SmsSender $sender): void
    {
        try {
            $sender->send($this->phoneNumber, $this->message);
        } catch (SmsNotSent) {
            // Échec déjà enregistré dans sms_messages et dans les logs
        }
    }
}
