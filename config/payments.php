<?php

return [
    'table_prefix' => env('ITMOSOFT_PAYMENTS_TABLE_PREFIX', 'itmosoft_'),
    'default_currency' => env('ITMOSOFT_PAYMENTS_DEFAULT_CURRENCY', 'USD'),
    'statuses' => [
        'pending', 'authorized', 'captured', 'partially_refunded',
        'refunded', 'failed', 'cancelled',
    ],
    'gateways' => [
        'safepay' => [
            'enabled' => env('ITMOSOFT_PAYMENTS_SAFEPAY_ENABLED', false),
            'driver' => ItmoSoft\Payments\Gateways\SafepayGateway::class,
            'base_url' => env('SAFEPAY_BASE_URL', 'https://sandbox.api.getsafepay.com'),
            'api_key' => env('SAFEPAY_API_KEY'),
            'webhook_secret' => env('SAFEPAY_WEBHOOK_SECRET'),
            'intent' => env('SAFEPAY_INTENT', 'CYBERSOURCE'),
            'timeout' => env('SAFEPAY_TIMEOUT', 30),
            'connect_timeout' => env('SAFEPAY_CONNECT_TIMEOUT', 10),
            'idempotency_header' => env('SAFEPAY_IDEMPOTENCY_HEADER', 'Idempotency-Key'),
        ],
        'premier_payfast' => [
            'enabled' => env('ITMOSOFT_PAYMENTS_PREMIER_PAYFAST_ENABLED', false),
            'driver' => ItmoSoft\Payments\Gateways\PremierPayFastGateway::class,
            // Set this to the exact API host supplied by Premier PayFast for your merchant account.
            'base_url' => env('PREMIER_PAYFAST_BASE_URL'),
            'merchant_id' => env('PREMIER_PAYFAST_MERCHANT_ID'),
            'secured_key' => env('PREMIER_PAYFAST_SECURED_KEY'),
            'customer_ip' => env('PREMIER_PAYFAST_CUSTOMER_IP'),
            'timeout' => env('PREMIER_PAYFAST_TIMEOUT', 30),
            'connect_timeout' => env('PREMIER_PAYFAST_CONNECT_TIMEOUT', 10),
        ],
    ],
];
