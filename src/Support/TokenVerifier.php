<?php

namespace Ferga\ZainCash\Support;

use Ferga\ZainCash\Exceptions\InvalidTokenException;
use InvalidArgumentException;

/**
 * Checks the JSON Web Tokens ZainCash sends back on the redirect and the
 * webhook: HMAC signature with your API key, the algorithm we expect (never
 * "none"), and the exp / nbf / iat times.
 */
final class TokenVerifier
{
    private const array HASHES = ['HS256' => 'sha256', 'HS384' => 'sha384', 'HS512' => 'sha512'];

    public function __construct(
        #[\SensitiveParameter]
        private readonly string $key,
        private readonly string $algorithm = 'HS256',
        private readonly int $leeway = 60,
        private readonly bool $requireExpiry = false,
    ) {
        if (! isset(self::HASHES[$algorithm])) {
            throw new InvalidArgumentException("Unsupported token algorithm [{$algorithm}]. Use HS256, HS384 or HS512.");
        }

        if ($key === '') {
            throw new InvalidArgumentException('The token key must not be empty.');
        }
    }

    /**
     * @return array<string, mixed> The token's claims.
     *
     * @throws InvalidTokenException
     */
    public function verify(string $token): array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3 || in_array('', $parts, true)) {
            throw InvalidTokenException::malformed();
        }

        [$encodedHeader, $encodedClaims, $encodedSignature] = $parts;

        $header = $this->decodeJson($encodedHeader);

        if (($header['alg'] ?? null) !== $this->algorithm) {
            throw InvalidTokenException::wrongAlgorithm();
        }

        $expected = hash_hmac(self::HASHES[$this->algorithm], "{$encodedHeader}.{$encodedClaims}", $this->key, true);

        if (! hash_equals($expected, $this->decode($encodedSignature))) {
            throw InvalidTokenException::badSignature();
        }

        $claims = $this->decodeJson($encodedClaims);
        $this->checkTimes($claims);

        return $claims;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function checkTimes(array $claims): void
    {
        $now = time();

        if (isset($claims['exp'])) {
            if (! is_numeric($claims['exp'])) {
                throw InvalidTokenException::malformed();
            }

            if ($now - $this->leeway >= (int) $claims['exp']) {
                throw InvalidTokenException::expired();
            }
        } elseif ($this->requireExpiry) {
            throw InvalidTokenException::missingExpiry();
        }

        foreach (['nbf', 'iat'] as $claim) {
            if (isset($claims[$claim]) && (! is_numeric($claims[$claim]) || (int) $claims[$claim] > $now + $this->leeway)) {
                throw InvalidTokenException::notYetValid();
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $part): array
    {
        $data = json_decode($this->decode($part), true);

        if (! is_array($data) || array_is_list($data)) {
            throw InvalidTokenException::malformed();
        }

        return $data;
    }

    private function decode(string $part): string
    {
        $decoded = base64_decode(strtr($part, '-_', '+/'), true);

        if ($decoded === false) {
            throw InvalidTokenException::malformed();
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['algorithm' => $this->algorithm, 'leeway' => $this->leeway, 'key' => '********'];
    }
}
