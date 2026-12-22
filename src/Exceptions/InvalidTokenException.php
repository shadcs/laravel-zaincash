<?php

namespace Ferga\ZainCash\Exceptions;

/**
 * A redirect or webhook token failed its checks: changed, signed with
 * another key, expired, or not a token at all.
 */
class InvalidTokenException extends ZainCashException
{
    public static function malformed(): self
    {
        return new self('The ZainCash token is malformed.');
    }

    public static function wrongAlgorithm(): self
    {
        return new self('The ZainCash token uses an algorithm we do not accept.');
    }

    public static function badSignature(): self
    {
        return new self('The ZainCash token signature is not valid.');
    }

    public static function expired(): self
    {
        return new self('The ZainCash token has expired.');
    }

    public static function notYetValid(): self
    {
        return new self('The ZainCash token is not valid yet.');
    }

    public static function missingExpiry(): self
    {
        return new self('The ZainCash token has no expiry time.');
    }

    public static function missingClaim(string $claim): self
    {
        return new self("The ZainCash token has no {$claim}.");
    }
}
