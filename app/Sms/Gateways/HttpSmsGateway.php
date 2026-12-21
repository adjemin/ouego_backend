<?php

namespace App\Sms\Gateways;

use App\Sms\Contracts\SmsGateway;
use App\Sms\Exceptions\SmsGatewayException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

abstract class HttpSmsGateway implements SmsGateway
{
    protected function config(string $key): mixed
    {
        return config("sms.providers.{$this->code()}.{$key}");
    }

    protected function hasConfig(string ...$keys): bool
    {
        foreach ($keys as $key) {
            if (empty($this->config($key))) {
                return false;
            }
        }

        return true;
    }

    /** Exécute l'appel ; l'exception d'origine n'est pas reprise, car elle peut contenir l'URL et le compte. */
    protected function call(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw new SmsGatewayException('Pas de réponse du service (délai dépassé ou réseau)');
        }
    }

    /**
     * Erreur du service, sans le texte du SMS ni aucune suite de 4 chiffres ou plus (code OTP, numéro).
     */
    protected function refused(Response $response, string $message, mixed $code = null, mixed $detail = null): SmsGatewayException
    {
        $detail = is_array($detail) ? implode(' ; ', array_filter($detail, 'is_string')) : (string) $detail;
        $detail = str_replace($message, '[texte]', $detail);
        $detail = mb_substr(preg_replace('/\d{4,}/', '****', $detail), 0, 200);

        return new SmsGatewayException(trim(
            'HTTP '.$response->status()
            .(is_scalar($code) && $code !== '' ? ' '.mb_substr((string) $code, 0, 20) : '')
            .($detail !== '' ? " : {$detail}" : '')
        ));
    }
}
