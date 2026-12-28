<?php

/*
|--------------------------------------------------------------------------
| ZainCash payment gateway (API v2)
|--------------------------------------------------------------------------
|
| Written from the ZainCash Payment Gateway integration guide v1.0
| (https://docs.zaincash.iq/#QuickStart) and other public v2 integrations.
| Lines marked "TODO: confirm" have not been checked against ZainCash itself.
| They live here, not in code, so they can be corrected from .env or a
| published config file.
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
    | ZainCash sends back on the redirect and the webhook. ZainCash also gives
    | you a service type (e.g. "JAWS"), which every payment must carry.
    */
    'credentials' => [
        'test' => [
            'client_id' => env('ZAINCASH_TEST_CLIENT_ID'),
            'client_secret' => env('ZAINCASH_TEST_CLIENT_SECRET'),
            'api_key' => env('ZAINCASH_TEST_API_KEY'),
            'service_type' => env('ZAINCASH_TEST_SERVICE_TYPE'),
        ],
        'production' => [
            'client_id' => env('ZAINCASH_PRODUCTION_CLIENT_ID'),
            'client_secret' => env('ZAINCASH_PRODUCTION_CLIENT_SECRET'),
            'api_key' => env('ZAINCASH_PRODUCTION_API_KEY'),
            'service_type' => env('ZAINCASH_PRODUCTION_SERVICE_TYPE'),
        ],
    ],

    'endpoints' => [
        'token' => env('ZAINCASH_TOKEN_PATH', '/oauth2/token'),
        'init' => env('ZAINCASH_INIT_PATH', '/api/v2/payment-gateway/transaction/init'),
        'inquiry' => env('ZAINCASH_INQUIRY_PATH', '/api/v2/payment-gateway/transaction/inquiry/{transactionId}'),
        'reverse' => env('ZAINCASH_REVERSE_PATH', '/api/v2/payment-gateway/transaction/reverse'),
    ],

    'oauth' => [
        'scope' => env('ZAINCASH_SCOPE', 'payment:read payment:write reverse:write'),
        'client_auth' => env('ZAINCASH_CLIENT_AUTH', 'body'), // body | basic
    ],

    // ZainCash accepts IQD only, in whole dinars.
    'currency' => 'IQD',

    // en, ar or ku.
    'language' => env('ZAINCASH_LANGUAGE', 'en'),

    /*
    | Where each value sits in requests, responses and tokens. Dots mean
    | nesting. For responses and token claims, each entry lists the places to
    | look, in order; the first one present wins.
    */
    'fields' => [
        'init_request' => [
            'external_reference' => 'externalReferenceId',
            'order_id' => 'orderId',
            'service_type' => 'serviceType',
            'amount' => 'amount.value',
            'currency' => 'amount.currency',
            'success_url' => 'redirectUrls.successUrl',
            'failure_url' => 'redirectUrls.failureUrl',
            // ZainCash accepts "description" but nothing says it's used, so it isn't sent.
            'description' => null,
            'language' => 'language',
            // The webhook is registered once, for the merchant account. Name a field
            // here if ZainCash ever takes one with each payment.
            'webhook_url' => null,
        ],
        'init_response' => [
            'transaction_id' => ['transactionDetails.transactionId', 'transactionId', 'data.transactionId', 'id'],
            'redirect_url' => ['redirectUrl', 'data.redirectUrl'],
            'expires_at' => ['expiryTime'],
        ],
        // ZainCash refuses with HTTP 200 and the reason here.
        'error' => ['err.msg'],
        'transaction' => [
            'transaction_id' => ['transactionDetails.transactionId', 'transactionId', 'data.transactionId', 'id'],
            'external_reference' => ['transactionDetails.externalReferenceId', 'externalReferenceId', 'data.externalReferenceId'],
            'order_id' => ['transactionDetails.orderId', 'orderId', 'data.orderId'],
            'status' => ['status', 'data.status', 'transactionStatus'],
            'amount' => ['transactionDetails.amount.value', 'amount.value', 'amount', 'data.amount.value', 'data.amount'],
            'currency' => ['transactionDetails.amount.currency', 'amount.currency', 'currency', 'data.amount.currency', 'data.currency'],
        ],
        'reverse_request' => [
            'transaction_id' => 'transactionId',
            'external_reference' => 'externalReferenceId',
            'reason' => 'reason',
        ],
        'token_claims' => [
            'transaction_id' => ['data.transactionId', 'transactionId', 'transaction_id', 'id'],
            'external_reference' => ['data.externalReferenceId', 'externalReferenceId'],
            'status' => ['data.currentStatus', 'status'],
        ],
        // Where the webhook puts its signed token: a body field, else a Bearer header.
        'webhook_token' => ['webhook_token', 'token', 'webhookToken', 'data.token'],
        // Query parameter ZainCash adds to the success / failure URL.
        'redirect_token' => 'token',
    ],

    /*
    | Status words that count as paid, failed or reversed. Anything else is
    | treated as still pending (PENDING, OTP_SENT, and
    | CUSTOMER_AUTHENTICATION_REQUIRED among them). Compared without regard
    | to case. COMPLETED is ZainCash's word for a finished reversal, so it is
    | never a paid payment: it counts only in the answer to a reversal.
    */
    'statuses' => [
        'success' => ['SUCCESS'],
        'failed' => ['FAILED', 'FAILURE', 'DECLINED', 'REJECTED', 'CANCELLED', 'CANCELED', 'EXPIRED', 'ERROR'],
        'reversed' => ['REFUNDED', 'REVERSED'],
        'reversal_done' => ['COMPLETED'],
    ],

    'jwt' => [
        // Only HMAC algorithms are accepted; "none" never is.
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
