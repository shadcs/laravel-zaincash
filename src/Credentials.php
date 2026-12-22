<?php

namespace Ferga\ZainCash;

use Ferga\ZainCash\Exceptions\ConfigurationException;

/**
 * The merchant credentials for one environment.
 */
final readonly class Credentials
{
    public function __construct(
        public string $clientId,
        #[\SensitiveParameter]
        public string $clientSecret,
        #[\SensitiveParameter]
        public string $apiKey,
    ) {}

    /**
     * @param  array<string, mixed>  $config  One "zaincash.credentials.{environment}" array.
     */
    public static function fromConfig(array $config, string $prefix = 'credentials'): self
    {
        foreach (['client_id', 'client_secret', 'api_key'] as $key) {
            if (! isset($config[$key]) || trim((string) $config[$key]) === '') {
                throw ConfigurationException::missing("{$prefix}.{$key}");
            }
        }

        return new self((string) $config['client_id'], (string) $config['client_secret'], (string) $config['api_key']);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['clientId' => $this->clientId, 'clientSecret' => '********', 'apiKey' => '********'];
    }
}
