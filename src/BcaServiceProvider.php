<?php

namespace ESolution\BCAPayment;

use ESolution\BCAPayment\Contracts\BcaClientInterface;
use ESolution\BCAPayment\Support\ValueObjects\BcaConfig;
use Illuminate\Support\ServiceProvider;

class BcaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/bca-openapi.php', 'bca');

        $this->app->singleton(BcaManager::class, function ($app) {
            $config = BcaConfig::fromArray($app['config']->get('bca', []));

            return new BcaManager($config);
        });

        $this->app->alias(BcaManager::class, 'bca');

        $this->app->bind(BcaClientInterface::class, function ($app) {
            return $app->make(BcaManager::class);
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/bca-openapi.php' => config_path('bca.php'),
        ], 'bca-config');

        if ($this->app->runningInConsole()) {
            $this->commands([Console\InstallCommand::class]);
        }
    }
}
