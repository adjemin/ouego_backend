<?php

namespace App\Sms\Exceptions;

/** Le service n'a pas accepté le SMS. Le message est enregistré : il ne contient ni texte du SMS ni clé. */
class SmsGatewayException extends \RuntimeException {}
