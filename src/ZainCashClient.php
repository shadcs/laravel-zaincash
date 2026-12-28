<?php

namespace Ferga\ZainCash;

use Ferga\ZainCash\Data\Checkout;
use Ferga\ZainCash\Data\PaymentRequest;
use Ferga\ZainCash\Data\Transaction;
use Ferga\ZainCash\Enums\Environment;
use Ferga\ZainCash\Exceptions\ApiException;
use Ferga\ZainCash\Exceptions\ConfigurationException;
use Ferga\ZainCash\Exceptions\ConnectionException;
use Ferga\ZainCash\Exceptions\InvalidTokenException;
use Ferga\ZainCash\Exceptions\PaymentMismatchException;
use Ferga\ZainCash\Support\Fields;
use Ferga\ZainCash\Support\TokenVerifier;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Client for the ZainCash payment gateway API v2.
 *
 * The flow: createPayment() gives you a URL to send the customer to. They
 * pay in ZainCash and come back to your success or failure URL with a
 * signed token. Don't trust that redirect on its own: verifyRedirect()
 * checks the token and then asks ZainCash itself, with inquiry().
 */
class ZainCashClient
{
    /**
     * @param  array<string, mixed>  $config  The "zaincash" config array.
     */
    public function __construct(
        protected HttpFactory $http,
        protected CacheFactory $cache,
        protected array $config,
    ) {}

    /**
     * Start a payment and get the page to send the customer to.
     *
     * @param  PaymentRequest|array<string, mixed>  $request
     *
     * @throws ApiException|ConnectionException|ConfigurationException
     */
    public function createPayment(PaymentRequest|array $request): Checkout
    {
        $request = $request instanceof PaymentRequest ? $request : PaymentRequest::fromArray($request);

        $body = Fields::build(
            (array) $this->field('init_request'),
            ['service_type' => $this->serviceType()] + $request->values((string) ($this->config['currency'] ?? 'IQD'), $this->config['language'] ?? null),
        );

        $response = $this->send('payment', fn (PendingRequest $http): Response => $http->post($this->endpoint('init'), $body));
        $data = $this->json('payment', $response);

        $transactionId = Fields::string($data, (array) $this->field('init_response.transaction_id'));
        $redirectUrl = Fields::string($data, (array) $this->field('init_response.redirect_url'));

        if ($transactionId === null) {
            throw ApiException::unexpectedBody('payment', $response, 'a transaction ID');
        }

        if ($redirectUrl === null || filter_var($redirectUrl, FILTER_VALIDATE_URL) === false) {
            throw ApiException::unexpectedBody('payment', $response, 'a redirect URL');
        }

        return new Checkout($transactionId, $redirectUrl, $request->externalReferenceId, $data, $this->time(Fields::string($data, (array) $this->field('init_response.expires_at'))));
    }

    /**
     * Ask ZainCash for a transaction's current state. This is the answer to
     * trust: tokens and redirects only tell you which transaction to ask about.
     *
     * @throws ApiException|ConnectionException|ConfigurationException
     */
    public function inquiry(string $transactionId): Transaction
    {
        $this->assertTransactionId($transactionId);

        $path = str_replace('{transactionId}', rawurlencode($transactionId), $this->endpoint('inquiry'));
        $response = $this->send('inquiry', fn (PendingRequest $http): Response => $http->get($path), retryable: true);

        return $this->transaction($this->json('inquiry', $response));
    }

    /**
     * Inquire, then make sure the transaction is the one you expect: the
     * same transaction, the exact amount in IQD, and your reference if given.
     * Check isPaid() on the result: a matching transaction may still be
     * pending or failed.
     *
     * @throws PaymentMismatchException|ApiException|ConnectionException|ConfigurationException
     */
    public function confirm(string $transactionId, int $expectedAmount, ?string $externalReferenceId = null): Transaction
    {
        $transaction = $this->inquiry($transactionId);

        if ($transaction->transactionId !== null && $transaction->transactionId !== $transactionId) {
            throw new PaymentMismatchException("ZainCash answered about transaction {$transaction->transactionId} instead of {$transactionId}.", $transaction);
        }

        $currency = (string) ($this->config['currency'] ?? 'IQD');

        if (($reason = $transaction->mismatch($expectedAmount, $externalReferenceId, $currency)) !== null) {
            throw new PaymentMismatchException("ZainCash transaction {$transactionId} doesn't match this order: {$reason}.", $transaction);
        }

        return $transaction;
    }

    /**
     * Check the token ZainCash adds to your success or failure URL, then
     * confirm() the transaction it names.
     *
     * @throws InvalidTokenException|PaymentMismatchException|ApiException|ConnectionException|ConfigurationException
     */
    public function verifyRedirect(string $token, int $expectedAmount, ?string $externalReferenceId = null): Transaction
    {
        $claims = $this->verifyToken($token);
        $transactionId = $this->claim($claims, 'transaction_id') ?? throw InvalidTokenException::missingClaim('transaction ID');

        $tokenReference = $this->claim($claims, 'external_reference');

        if ($externalReferenceId !== null && $tokenReference !== null && $tokenReference !== $externalReferenceId) {
            throw new PaymentMismatchException('The ZainCash redirect is for another order.');
        }

        return $this->confirm($transactionId, $expectedAmount, $externalReferenceId);
    }

    /**
     * The token on a redirect request, if there is one.
     */
    public function redirectToken(Request $request): ?string
    {
        $token = $request->query((string) $this->field('redirect_token', 'token'));

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Check a token's signature and times and return its claims.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidTokenException|ConfigurationException
     */
    public function verifyToken(string $token): array
    {
        $jwt = (array) ($this->config['jwt'] ?? []);

        return (new TokenVerifier(
            $this->credentials()->apiKey,
            (string) ($jwt['algorithm'] ?? 'HS256'),
            (int) ($jwt['leeway'] ?? 60),
            (bool) ($jwt['require_expiry'] ?? false),
        ))->verify($token);
    }

    /**
     * One claim from a verified token, read with config('zaincash.fields.token_claims').
     *
     * @param  array<string, mixed>  $claims
     */
    public function claim(array $claims, string $name): ?string
    {
        return Fields::string($claims, (array) $this->field("token_claims.{$name}", $name));
    }

    /**
     * Reverse a payment. Never retried automatically: a request that timed
     * out may still have gone through, so check with inquiry() first.
     *
     * @throws ApiException|ConnectionException|ConfigurationException
     */
    public function reverse(string $transactionId, ?string $reason = null, ?string $externalReferenceId = null): Transaction
    {
        $this->assertTransactionId($transactionId);

        $body = Fields::build((array) $this->field('reverse_request'), [
            'transaction_id' => $transactionId,
            'external_reference' => $externalReferenceId ?? (string) Str::uuid(),
            'reason' => $reason,
        ]);

        $response = $this->send('reversal', fn (PendingRequest $http): Response => $http->post($this->endpoint('reverse'), $body));

        // Here COMPLETED means the reversal went through, never that a payment did.
        $words = (array) ($this->config['statuses'] ?? []);

        return $this->transaction($this->json('reversal', $response), [
            'reversed' => array_merge((array) ($words['reversed'] ?? []), (array) ($words['reversal_done'] ?? [])),
            'failed' => (array) ($words['failed'] ?? []),
        ]);
    }

    public function environment(): Environment
    {
        $environment = (string) ($this->config['environment'] ?? Environment::Test->value);

        return Environment::tryFrom($environment) ?? throw ConfigurationException::invalidEnvironment($environment);
    }

    public function baseUrl(): string
    {
        $environment = $this->environment()->value;
        $url = $this->config['base_urls'][$environment] ?? null;

        if (! is_string($url) || $url === '') {
            throw ConfigurationException::missing("base_urls.{$environment}");
        }

        return rtrim($url, '/');
    }

    public function credentials(): Credentials
    {
        $environment = $this->environment()->value;

        return Credentials::fromConfig((array) ($this->config['credentials'][$environment] ?? []), "credentials.{$environment}");
    }

    /**
     * The service type ZainCash gave you, which every payment must carry.
     */
    public function serviceType(): string
    {
        $environment = $this->environment()->value;
        $type = trim((string) ($this->config['credentials'][$environment]['service_type'] ?? ''));

        return $type !== '' ? $type : throw ConfigurationException::missing("credentials.{$environment}.service_type");
    }

    /**
     * Whether the current environment has a host, all three credentials and a service type.
     */
    public function isConfigured(): bool
    {
        try {
            $this->credentials();
            $this->serviceType();
            $this->baseUrl();

            return true;
        } catch (ConfigurationException) {
            return false;
        }
    }

    /**
     * A request with the base URL and timeouts, without authentication.
     * Only connection failures are retried, and only when $retryable.
     */
    public function request(bool $retryable = false): PendingRequest
    {
        $http = (array) ($this->config['http'] ?? []);

        $request = $this->http
            ->baseUrl($this->baseUrl())
            ->acceptJson()
            ->timeout((int) ($http['timeout'] ?? 30))
            ->connectTimeout((int) ($http['connect_timeout'] ?? 10));

        $retries = (int) ($http['retries'] ?? 0);

        if ($retryable && $retries > 0) {
            $request->retry(
                $retries + 1,
                (int) ($http['retry_delay'] ?? 200),
                fn (\Throwable $exception): bool => $exception instanceof HttpConnectionException,
                throw: false,
            );
        }

        return $request;
    }

    /**
     * An OAuth2 access token, reused from the cache until shortly before it expires.
     *
     * @throws ApiException|ConnectionException|ConfigurationException
     */
    public function accessToken(): string
    {
        $key = $this->tokenCacheKey();

        $token = $this->store()->get($key);

        if (is_string($token) && $token !== '') {
            return $token;
        }

        $credentials = $this->credentials();
        $oauth = (array) ($this->config['oauth'] ?? []);
        $form = array_filter(['grant_type' => 'client_credentials', 'scope' => $oauth['scope'] ?? null]);
        $request = $this->request(retryable: true)->asForm();

        if (($oauth['client_auth'] ?? 'body') === 'basic') {
            $request->withBasicAuth($credentials->clientId, $credentials->clientSecret);
        } else {
            $form += ['client_id' => $credentials->clientId, 'client_secret' => $credentials->clientSecret];
        }

        try {
            $response = $request->post($this->endpoint('token'), $form);
        } catch (HttpConnectionException $exception) {
            throw new ConnectionException('Could not reach ZainCash for an access token.', 0, $exception);
        }

        if ($response->failed()) {
            throw ApiException::fromResponse('access token', $response, keepBody: false);
        }

        $token = $response->json('access_token');

        if (! is_string($token) || $token === '') {
            throw ApiException::unexpectedBody('access token', $response, 'an access_token', keepBody: false);
        }

        $expiresIn = (int) ($response->json('expires_in') ?? 300);
        $this->store()->put($key, $token, max(10, $expiresIn - 60));

        return $token;
    }

    public function forgetAccessToken(): void
    {
        $this->store()->forget($this->tokenCacheKey());
    }

    /**
     * Sends an authenticated request. A 401 means our cached token was
     * refused, so it's renewed and the request sent once more.
     *
     * @param  callable(PendingRequest): Response  $call
     */
    protected function send(string $operation, callable $call, bool $retryable = false): Response
    {
        $attempt = fn (): Response => $call($this->request($retryable)->asJson()->withToken($this->accessToken()));

        try {
            $response = $attempt();

            if ($response->status() === 401) {
                $this->forgetAccessToken();
                $response = $attempt();
            }
        } catch (HttpConnectionException $exception) {
            throw new ConnectionException("Could not reach ZainCash for the {$operation}: {$exception->getMessage()}", 0, $exception);
        }

        if ($response->failed()) {
            throw ApiException::fromResponse($operation, $response);
        }

        return $response;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function json(string $operation, Response $response): array
    {
        $body = $response->json();

        if (! is_array($body)) {
            throw new ApiException("ZainCash {$operation} answered with a body that isn't JSON.", $response->status());
        }

        if (($reason = Fields::string($body, (array) $this->field('error', []))) !== null) {
            throw ApiException::refused($operation, $response, $reason, $body);
        }

        return $body;
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<string, list<string>>|null  $statuses  Defaults to config('zaincash.statuses').
     */
    protected function transaction(array $body, ?array $statuses = null): Transaction
    {
        return Transaction::fromArray($body, (array) $this->field('transaction'), $statuses ?? (array) ($this->config['statuses'] ?? []));
    }

    protected function time(?string $value): ?\DateTimeImmutable
    {
        try {
            return $value === null ? null : new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    protected function endpoint(string $name): string
    {
        $path = $this->config['endpoints'][$name] ?? null;

        if (! is_string($path) || $path === '') {
            throw ConfigurationException::missing("endpoints.{$name}");
        }

        return '/'.ltrim($path, '/');
    }

    protected function field(string $path, mixed $default = null): mixed
    {
        return data_get($this->config['fields'] ?? [], $path, $default);
    }

    protected function store(): Repository
    {
        return $this->cache->store($this->config['cache']['store'] ?? null);
    }

    protected function tokenCacheKey(): string
    {
        $prefix = (string) ($this->config['cache']['prefix'] ?? 'zaincash');

        return "{$prefix}:token:".hash('sha256', $this->baseUrl().'|'.$this->credentials()->clientId);
    }

    private function assertTransactionId(string $transactionId): void
    {
        if (trim($transactionId) === '' || strlen($transactionId) > 200) {
            throw new InvalidArgumentException('A ZainCash transaction ID is required.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['environment' => $this->config['environment'] ?? null, 'credentials' => '********'];
    }
}
