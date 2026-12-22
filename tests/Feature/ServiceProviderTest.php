<?php

namespace Ferga\ZainCash\Tests\Feature;

use Ferga\ZainCash\Facades\ZainCash;
use Ferga\ZainCash\Tests\TestCase;
use Ferga\ZainCash\ZainCashClient;
use Ferga\ZainCash\ZainCashServiceProvider;

class ServiceProviderTest extends TestCase
{
    public function test_client_is_a_singleton_behind_the_facade(): void
    {
        $this->assertSame($this->app->make(ZainCashClient::class), ZainCash::getFacadeRoot());
        $this->assertSame($this->app->make(ZainCashClient::class), $this->app->make('zaincash'));
    }

    public function test_config_defaults_to_the_test_environment_and_is_publishable(): void
    {
        $this->assertSame('test', (require __DIR__.'/../../config/zaincash.php')['environment']);
        $this->assertSame('https://pg-api-uat.zaincash.iq', config('zaincash.base_urls.test'));

        $published = array_map('realpath', array_keys(ZainCashServiceProvider::pathsToPublish(ZainCashServiceProvider::class, 'zaincash-config')));
        $this->assertContains(realpath(__DIR__.'/../../config/zaincash.php'), $published);
    }

    public function test_client_dump_hides_secrets(): void
    {
        $dump = print_r($this->app->make(ZainCashClient::class), true);

        foreach ([self::CLIENT_SECRET, self::API_KEY] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }
}
