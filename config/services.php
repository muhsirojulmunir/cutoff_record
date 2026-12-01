<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    /*
    | Google Drive — penampung bukti pembayaran kas kecil.
    | GOOGLE_DRIVE_CREDENTIALS : path absolut file JSON Service Account.
    | GOOGLE_DRIVE_ROOT_FOLDER : ID atau link folder induk yang di-share
    |                            ke email service account (akses Editor).
    */
    'google_drive' => [
        'credentials' => env('GOOGLE_DRIVE_CREDENTIALS'),
        'root_folder' => env('GOOGLE_DRIVE_ROOT_FOLDER'),
    ],

    'shopee' => [
        'host'        => env('SHOPEE_API_HOST', 'https://partner.shopeemobile.com'),
        'webhook_url' => env('SHOPEE_WEBHOOK_URL'),
    ],

    'tiktok' => [
        'auth_host' => env('TIKTOK_AUTH_HOST', 'https://auth.tiktok-shops.com'),
        'open_host' => env('TIKTOK_OPEN_HOST', 'https://open-api.tiktokglobalshop.com'),
        'auth_url'  => env('TIKTOK_AUTH_URL', 'https://services.tiktokshop.com/open/authorize'),
    ],

    'instagram' => [
        'access_token' => env('INSTAGRAM_ACCESS_TOKEN'),
        'account_id'   => env('INSTAGRAM_ACCOUNT_ID'),
    ],

    'warehouse' => [
        'name'     => env('WAREHOUSE_NAME', 'Gudang Utama Record Shoes'),
        'address'  => env('WAREHOUSE_ADDRESS', 'Jalan Kyai Tambak Deres No. 32, Bulak'),
        'district' => env('WAREHOUSE_DISTRICT', 'Bulak'),
        'city'     => env('WAREHOUSE_CITY', 'Kota Surabaya'),
        'state'    => env('WAREHOUSE_PROVINCE', 'Jawa Timur'),
        'zipcode'  => env('WAREHOUSE_ZIPCODE', '60124'),
    ],

    'cron' => [
        'sync_token' => env('CRON_SYNC_TOKEN'),
    ],

];
