<?php

namespace Ferga\ZainCash;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

class ZainCashServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/zaincash.php', 'zaincash');

        $this->app->singleton(ZainCashClient::class, fn (Application $app): ZainCashClient => new ZainCashClient(
            $app->make(HttpFactory::class),
            $app->make(CacheFactory::class),
            (array) $app['config']->get('zaincash'),
        ));

        $this->app->alias(ZainCashClient::class, 'zaincash');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/zaincash.php' => config_path('zaincash.php'),
            ], 'zaincash-config');
        }

        if ((bool) config('zaincash.webhook.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/zaincash.php');
        }
    }
}
