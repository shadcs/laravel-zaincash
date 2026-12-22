<?php

namespace Ferga\ZainCash\Exceptions;

class ConfigurationException extends ZainCashException
{
    public static function missing(string $key): self
    {
        return new self("ZainCash is not configured: set config('zaincash.{$key}') (see the ZAINCASH_* variables).");
    }

    public static function invalidEnvironment(string $environment): self
    {
        return new self("Unknown ZainCash environment [{$environment}]. Use \"test\" or \"production\".");
    }
}
