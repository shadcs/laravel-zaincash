<?php

namespace Ferga\ZainCash\Tests;

use Ferga\ZainCash\Facades\ZainCash;
use Ferga\ZainCash\ZainCashServiceProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    public const string CLIENT_ID = 'test-client';

    public const string CLIENT_SECRET = 'test-client-secret';

    public const string API_KEY = 'test-api-key-for-signing-tokens';

    public const string SERVICE_TYPE = 'JAWS';

    public const string BASE = 'https://pg-api-uat.zaincash.iq';

    public const string ACCESS_TOKEN = 'test-access-token';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    protected function getPackageProviders($app): array
    {
        return [ZainCashServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['ZainCash' => ZainCash::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('zaincash.environment', 'test');
        $app['config']->set('zaincash.credentials.test', [
            'client_id' => self::CLIENT_ID,
            'client_secret' => self::CLIENT_SECRET,
            'api_key' => self::API_KEY,
            'service_type' => self::SERVICE_TYPE,
        ]);
        $app['config']->set('zaincash.http.retry_delay', 0);
    }

    /**
     * The OAuth2 token response, shaped as the standard client-credentials grant.
     *
     * @return array<string, mixed>
     */
    protected function tokenResponse(): array
    {
        return ['access_token' => self::ACCESS_TOKEN, 'token_type' => 'Bearer', 'expires_in' => 3600];
    }

    /**
     * @return array<string, mixed>
     */
    protected function transaction(string $status = 'SUCCESS', int $amount = 25000, string $reference = 'b3f1c1de-8a55-4bb5-9d61-3c0d0b7c8f10'): array
    {
        return [
            'status' => $status,
            'transactionDetails' => [
                'transactionId' => 'TX-1001',
                'externalReferenceId' => $reference,
                'orderId' => 'INV-77',
                'amount' => ['value' => $amount, 'currency' => 'IQD'],
            ],
        ];
    }

    /**
     * A JWT signed the way ZainCash signs its redirect and webhook tokens.
     *
     * @param  array<string, mixed>  $claims
     */
    protected function jwt(array $claims, string $key = self::API_KEY, string $alg = 'HS256'): string
    {
        $encode = fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $header = $encode(json_encode(['alg' => $alg, 'typ' => 'JWT']));
        $body = $encode(json_encode($claims + ['iat' => time(), 'exp' => time() + 600]));
        $hash = ['HS256' => 'sha256', 'HS384' => 'sha384', 'HS512' => 'sha512'][$alg] ?? 'sha256';
        $signature = $alg === 'none' ? '' : $encode(hash_hmac($hash, "{$header}.{$body}", $key, true));

        return "{$header}.{$body}.{$signature}";
    }

    protected function sentWithBearer(Request $request): bool
    {
        return $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN);
    }
}
