<?php

namespace App\Sms\Contracts;

use App\Sms\Exceptions\SmsGatewayException;

interface SmsGateway
{
    public function code(): string;

    /** Les identifiants du service sont renseignés. */
    public function isConfigured(): bool;

    /**
     * @param  string  $phone  Numéro international avec +
     * @return string|null Identifiant du SMS chez le service
     *
     * @throws SmsGatewayException si le service n'a pas accepté le SMS
     */
    public function send(string $phone, string $message): ?string;
}
