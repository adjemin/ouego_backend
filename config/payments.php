<?php

return [

    // Nom du setting (table settings) qui désigne l'opérateur actif pour les nouveaux paiements
    'active_setting' => 'PAYMENT_ACTIVE_PROVIDER',

    // Durée de vie d'un paiement en attente avant d'être considéré comme expiré
    'pending_ttl_minutes' => 30,

    // Tentatives d'un remboursement avant de le marquer en échec et d'alerter
    'refund_max_attempts' => 5,
    // Mode test : si défini, chaque paiement en ligne est encaissé pour ce montant (XOF) au lieu du total de
    // la facture. Ignoré quand APP_ENV=production. À ne définir que sur un environnement de test.
    'test_amount' => env('PAYMENT_TEST_AMOUNT'),

    // Liens de retour vers les apps après la page de paiement de l'opérateur
    'return_deeplinks' => [
        'customers' => env('APP_PAYMENT_RETURN_DEEPLINK_CUSTOMER'),
        'drivers' => env('APP_PAYMENT_RETURN_DEEPLINK_DRIVER'),
    ],

    'providers' => [
        'jeko' => [
            'class' => App\Payments\Gateways\JekoGateway::class,
            'base_url' => env('JEKO_BASE_URL', 'https://api.jeko.africa'),
            'api_key' => env('JEKO_API_KEY'),
            'api_key_id' => env('JEKO_API_KEY_ID'),
            'store_id' => env('JEKO_STORE_ID'),
            'webhook_secret' => env('JEKO_WEBHOOK_SECRET'),
            'max_amount' => 2000000,
            'timeout' => 15,
            // Moyen de paiement OUEGO → paymentMethod d'un contact Jèko (remboursements).
            // La doc des contacts écrit orange_money, celle des transferts orange : à confirmer avec Jèko.
            'contact_methods' => [
                'orange' => env('JEKO_CONTACT_METHOD_ORANGE', 'orange_money'),
            ],
        ],

        // Opérateur simulé pour les environnements de test. Ignoré quand APP_ENV=production.
        'simulation' => [
            'class' => App\Payments\Gateways\SimulationGateway::class,
            'enabled' => env('PAYMENT_SIMULATION_ENABLED', false),
            'max_amount' => 2000000,
        ],
    ],
];
