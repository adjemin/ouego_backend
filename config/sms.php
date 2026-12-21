<?php

use App\Sms\Gateways\DjosendGateway;
use App\Sms\Gateways\OrangeGateway;
use App\Sms\Gateways\TwilioGateway;

return [

    /*
    | Services d'envoi de SMS. Leur activation, le service par défaut et le service de chaque réseau
    | se règlent dans le dashboard (tables sms_providers et sms_routes). Voir docs/SMS.md.
    */

    // Durée maximale d'un essai chez un service, en secondes
    'timeout' => 10,

    // Conservation de l'historique, en jours
    'retention_days' => 90,

    'providers' => [
        'orange' => [
            'class' => OrangeGateway::class,
            'base_url' => 'https://api.orange.com',
            'client_id' => env('SMS_CLIENT_ID'),
            'secret' => env('SMS_SECRET'),
            'sender_phone_number' => env('SENDER_PHONE_NUMBER', '+2250000'),
            'sender_name' => env('SENDER_NAME', 'OUEGO'),
        ],
        'twilio' => [
            'class' => TwilioGateway::class,
            'base_url' => 'https://api.twilio.com/2010-04-01',
            'account_sid' => env('TWILIO_ACCOUNT_SID'),
            // Identification par clé d'API (SK...) et son secret, ou à défaut par l'auth token du compte
            'api_key' => env('TWILIO_API_KEY'),
            'api_secret' => env('TWILIO_API_SECRET'),
            'auth_token' => env('TWILIO_AUTH_TOKEN'),
            // Numéro, nom d'expéditeur, ou Messaging Service (MG...)
            'from' => env('TWILIO_FROM'),
        ],
        'djosend' => [
            'class' => DjosendGateway::class,
            'base_url' => 'https://api.djosend.com/api/v1',
            'api_key' => env('DJOSEND_API_KEY'),
            // Vide : expéditeur par défaut du compte
            'sender_name_id' => env('DJOSEND_SENDER_NAME_ID'),
        ],
    ],

];
