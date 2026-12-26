<?php

declare(strict_types=1);

namespace LaPyme\Facturas;

use Illuminate\Support\ServiceProvider;
use LaPyme\Facturas\Services\WsaaAuthenticator;

final class FacturasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/facturas.php', 'facturas');

        // The factory is stateless. Tenant-specific clients and authenticators
        // are created per call and must never be registered as singletons.
        $this->app->singleton(ArcaClientFactory::class, fn (): ArcaClientFactory => new ArcaClientFactory());
    }

    public function boot(): void
    {
        $this->publishes([
            dirname(__DIR__).'/config/facturas.php' => config_path('facturas.php'),
        ], 'facturas-config');

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\FacturasCheckCommand::class,
                Console\FacturasInitCommand::class,
            ]);
        }
    }
}
