<?php

/*
|--------------------------------------------------------------------------
| ZainCash payment gateway (API v2)
|--------------------------------------------------------------------------
|
| Written from the ZainCash Payment Gateway integration guide v1.0
| (https://docs.zaincash.iq/#QuickStart). Lines marked "TODO: confirm" are
| names we could not read in the full reference yet. They live here, not in
| code, so they can be corrected from .env or a published config file.
|
*/

return [

    // "test" uses ZainCash's UAT environment, "production" takes real money.
    'environment' => env('ZAINCASH_ENVIRONMENT', 'test'),

    'base_urls' => [
        'test' => env('ZAINCASH_TEST_URL', 'https://pg-api-uat.zaincash.iq'),
        // TODO: confirm. ZainCash gives the production host with the merchant account.
        'production' => env('ZAINCASH_PRODUCTION_URL'),
    ],

    /*
    | One set of credentials per environment. The client ID and secret get an
    | OAuth2 access token; the API key checks the signature of the tokens
    | ZainCash sends back on the redirect and the webhook.
    */
    'credentials' => [
        'test' => [
            'client_id' => env('ZAINCASH_TEST_CLIENT_ID'),
            'client_secret' => env('ZAINCASH_TEST_CLIENT_SECRET'),
            'api_key' => env('ZAINCASH_TEST_API_KEY'),
        ],
        'production' => [
            'client_id' => env('ZAINCASH_PRODUCTION_CLIENT_ID'),
            'client_secret' => env('ZAINCASH_PRODUCTION_CLIENT_SECRET'),
            'api_key' => env('ZAINCASH_PRODUCTION_API_KEY'),
        ],
    ],

    'endpoints' => [
        'token' => env('ZAINCASH_TOKEN_PATH', '/oauth2/token'),
        'init' => env('ZAINCASH_INIT_PATH', '/api/v2/payment-gateway/transaction/init'),
        'inquiry' => env('ZAINCASH_INQUIRY_PATH', '/api/v2/payment-gateway/transaction/inquiry/{transactionId}'),
        'reverse' => env('ZAINCASH_REVERSE_PATH', '/api/v2/payment-gateway/transaction/reverse'),
    ],

    'oauth' => [
        // TODO: confirm the scope names and whether the secret goes in the body or as Basic auth.
        'scope' => env('ZAINCASH_SCOPE', 'payment:read payment:write reverse:write'),
        'client_auth' => env('ZAINCASH_CLIENT_AUTH', 'body'), // body | basic
    ],

    // ZainCash accepts IQD only, in whole dinars.
    'currency' => 'IQD',

    'language' => env('ZAINCASH_LANGUAGE', 'en'),

    /*
    | Where each value sits in requests, responses and tokens. Dots mean
    | nesting. For responses and token claims, each entry lists the places to
    | look, in order; the first one present wins.
    */
    'fields' => [
        // TODO: confirm every name in this block against the API reference.
        'init_request' => [
            'external_reference' => 'externalReferenceId',
            'order_id' => 'orderId',
            'amount' => 'amount.value',
            'currency' => 'amount.currency',
            'success_url' => 'successUrl',
            'failure_url' => 'failureUrl',
            'description' => 'description',
            'language' => 'language',
            // TODO: confirm. Set it if ZainCash takes a webhook URL with each payment
            // instead of one registered for the merchant account.
            'webhook_url' => null,
        ],
        'init_response' => [
            'transaction_id' => ['transactionId', 'data.transactionId', 'id'],
            'redirect_url' => ['redirectUrl', 'data.redirectUrl'],
        ],
        'transaction' => [
            'transaction_id' => ['transactionId', 'data.transactionId', 'id'],
            'external_reference' => ['externalReferenceId', 'data.externalReferenceId'],
            'order_id' => ['orderId', 'data.orderId'],
            'status' => ['status', 'data.status', 'transactionStatus'],
            'amount' => ['amount.value', 'amount', 'data.amount.value', 'data.amount'],
            'currency' => ['amount.currency', 'currency', 'data.amount.currency', 'data.currency'],
        ],
        'reverse_request' => [
            'transaction_id' => 'transactionId',
            'external_reference' => 'externalReferenceId',
            'reason' => 'reason',
        ],
        'token_claims' => [
            'transaction_id' => ['transactionId', 'transaction_id', 'id'],
            'external_reference' => ['externalReferenceId', 'orderId'],
            'status' => ['status'],
        ],
        // Where the webhook puts its signed token: a body field, else a Bearer header.
        'webhook_token' => ['token', 'webhookToken', 'data.token'],
        // Query parameter ZainCash adds to the success / failure URL.
        'redirect_token' => 'token',
    ],

    /*
    | Status words that count as paid, failed or reversed. Anything else is
    | treated as still pending. Compared without regard to case.
    */
    'statuses' => [
        // TODO: confirm the exact status list.
        'success' => ['SUCCESS', 'SUCCESSFUL', 'COMPLETED', 'PAID', 'APPROVED'],
        'failed' => ['FAILED', 'FAILURE', 'DECLINED', 'REJECTED', 'CANCELLED', 'CANCELED', 'EXPIRED', 'ERROR'],
        'reversed' => ['REVERSED', 'REFUNDED'],
    ],

    'jwt' => [
        // TODO: confirm. Only HMAC algorithms are accepted; "none" never is.
        'algorithm' => env('ZAINCASH_JWT_ALGORITHM', 'HS256'),
        // Seconds of clock difference allowed when checking exp / nbf / iat.
        'leeway' => (int) env('ZAINCASH_JWT_LEEWAY', 60),
        // Tokens without an "exp" claim are refused unless this is true.
        'require_expiry' => (bool) env('ZAINCASH_JWT_REQUIRE_EXPIRY', false),
    ],

    'http' => [
        'timeout' => (int) env('ZAINCASH_TIMEOUT', 30),
        'connect_timeout' => (int) env('ZAINCASH_CONNECT_TIMEOUT', 10),
        // Retries after a connection failure, for the token and inquiry only.
        // Payment and reversal requests are never retried automatically.
        'retries' => (int) env('ZAINCASH_RETRIES', 1),
        'retry_delay' => (int) env('ZAINCASH_RETRY_DELAY', 200),
    ],

    'cache' => [
        'store' => env('ZAINCASH_CACHE_STORE'),
        'prefix' => 'zaincash',
        // How long a webhook result is remembered, to ignore repeats.
        'webhook_ttl' => (int) env('ZAINCASH_WEBHOOK_DEDUP_SECONDS', 7 * 24 * 3600),
    ],

    'webhook' => [
        'enabled' => (bool) env('ZAINCASH_WEBHOOK_ENABLED', true),
        'path' => env('ZAINCASH_WEBHOOK_PATH', 'zaincash/webhook'),
        'middleware' => ['api'],
    ],

];
