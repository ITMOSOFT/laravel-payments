<?php

return [
    'table_prefix' => env('ITMOSOFT_PAYMENTS_TABLE_PREFIX', 'itmosoft_'),
    'default_currency' => env('ITMOSOFT_PAYMENTS_DEFAULT_CURRENCY', 'USD'),
    'statuses' => [
        'pending', 'authorized', 'captured', 'partially_refunded',
        'refunded', 'failed', 'cancelled',
    ],

    /*
     * Provider adapters are registered by name. Keep credentials in environment
     * variables or a secret manager; never commit live credentials.
     *
     * 'example' => [
     *     'enabled' => true,
     *     'driver' => App\Payments\ExampleGateway::class,
     *     'base_url' => env('EXAMPLE_GATEWAY_BASE_URL'),
     *     'token' => env('EXAMPLE_GATEWAY_TOKEN'),
     *     'timeout' => 30,
     *     'connect_timeout' => 10,
     *     'headers' => [],
     *     'idempotency_header' => 'Idempotency-Key',
     * ],
     */
    'gateways' => [],
];
