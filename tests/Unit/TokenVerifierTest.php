<?php

namespace Ferga\ZainCash\Tests\Unit;

use Ferga\ZainCash\Exceptions\InvalidTokenException;
use Ferga\ZainCash\Support\TokenVerifier;
use Ferga\ZainCash\Tests\TestCase;

class TokenVerifierTest extends TestCase
{
    private function verifier(bool $requireExpiry = false): TokenVerifier
    {
        return new TokenVerifier(self::API_KEY, 'HS256', leeway: 0, requireExpiry: $requireExpiry);
    }

    public function test_a_correctly_signed_token_returns_its_claims(): void
    {
        $claims = $this->verifier()->verify($this->jwt(['transactionId' => 'TX-1', 'status' => 'SUCCESS']));

        $this->assertSame('TX-1', $claims['transactionId']);
        $this->assertSame('SUCCESS', $claims['status']);
    }

    public function test_a_changed_payload_is_rejected(): void
    {
        [$header, , $signature] = explode('.', $this->jwt(['status' => 'FAILED']));
        $forged = rtrim(strtr(base64_encode(json_encode(['status' => 'SUCCESS', 'exp' => time() + 600])), '+/', '-_'), '=');

        $this->expectException(InvalidTokenException::class);
        $this->verifier()->verify("{$header}.{$forged}.{$signature}");
    }

    public function test_a_token_signed_with_another_key_is_rejected(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->verifier()->verify($this->jwt(['status' => 'SUCCESS'], key: 'someone-elses-key'));
    }

    public function test_an_expired_token_is_rejected(): void
    {
        $this->expectExceptionObject(InvalidTokenException::expired());
        $this->verifier()->verify($this->jwt(['status' => 'SUCCESS', 'exp' => time() - 5]));
    }

    public function test_a_token_that_is_not_valid_yet_is_rejected(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->verifier()->verify($this->jwt(['status' => 'SUCCESS', 'nbf' => time() + 300]));
    }

    public function test_the_none_algorithm_is_never_accepted(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->verifier()->verify($this->jwt(['status' => 'SUCCESS'], alg: 'none'));
    }

    public function test_a_different_algorithm_than_configured_is_rejected(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->verifier()->verify($this->jwt(['status' => 'SUCCESS'], alg: 'HS512'));
    }

    public function test_garbage_is_rejected(): void
    {
        foreach (['', 'abc', 'a.b', 'a.b.c.d', '!!.??.**'] as $token) {
            try {
                $this->verifier()->verify($token);
                $this->fail("Accepted [{$token}].");
            } catch (InvalidTokenException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_token_without_expiry_is_refused_when_expiry_is_required(): void
    {
        $encode = fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $header = $encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $encode(json_encode(['status' => 'SUCCESS']));
        $token = "{$header}.{$body}.".$encode(hash_hmac('sha256', "{$header}.{$body}", self::API_KEY, true));

        $this->assertSame('SUCCESS', $this->verifier()->verify($token)['status']);

        $this->expectException(InvalidTokenException::class);
        $this->verifier(requireExpiry: true)->verify($token);
    }

    public function test_only_hmac_algorithms_can_be_configured(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TokenVerifier(self::API_KEY, 'RS256');
    }

    public function test_the_key_is_hidden_from_dumps(): void
    {
        $this->assertStringNotContainsString(self::API_KEY, print_r($this->verifier(), true));
    }
}
