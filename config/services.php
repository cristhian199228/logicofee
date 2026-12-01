<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Biblioteca de SharePoint donde se suben los respaldos diarios de la base
    // de datos (app registrada en Microsoft Entra ID con permiso Sites.ReadWrite.All).
    'sharepoint' => [
        'tenant_id' => env('SHAREPOINT_TENANT_ID'),
        'client_id' => env('SHAREPOINT_CLIENT_ID'),
        'client_secret' => env('SHAREPOINT_CLIENT_SECRET'),
        'site_id' => env('SHAREPOINT_SITE_ID'),
        'carpeta' => env('SHAREPOINT_CARPETA', 'Respaldos LogiCoffee'),
        'dias_locales' => env('RESPALDOS_DIAS_LOCALES', 7),
        // Con clave, la copia fuera del sitio se cifra con GPG (AES-256).
        'clave_cifrado' => env('RESPALDO_CLAVE_CIFRADO'),
    ],

];
