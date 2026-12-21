<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Trace d'un SMS. `sent` veut dire accepté par le service, pas reçu par le téléphone.
 * Le texte n'est gardé que pour un SMS du dashboard en attente : un code OTP n'est jamais écrit ici.
 */
class SmsMessage extends Model
{
    const KIND_OTP = 'otp';

    const KIND_NOTIFICATION = 'notification';

    const KIND_DASHBOARD = 'dashboard';

    const STATUS_PENDING = 'pending';

    const STATUS_SENDING = 'sending';

    const STATUS_SENT = 'sent';

    const STATUS_FAILED = 'failed';

    public $fillable = [
        'kind', 'phone', 'network', 'status', 'provider_code', 'provider_message_id', 'attempts', 'body',
    ];

    protected $casts = ['attempts' => 'array'];

    protected $hidden = ['body'];
}
