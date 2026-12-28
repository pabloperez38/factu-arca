<?php

declare(strict_types=1);

namespace Pabloperez38\Facturas;

use Illuminate\Support\ServiceProvider;
use Pabloperez38\Facturas\Services\WsaaAuthenticator;

final class FacturasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/facturas.php', 'facturas');

        // The factory is stateless. Tenant-specific clients and authenticators
        // are created per call and must never be registered as singletons.
        $this->app->singleton(ArcaClientFactory::class, fn (): ArcaClientFactory => new ArcaClientFactory());

        // Backward-compatible default client for single-tenant applications.
        // Multitenant applications must resolve ArcaClientFactory and call
        // forTenant() with the active tenant's credentials.
        $this->app->bind(WsaaAuthenticator::class, function ($app): WsaaAuthenticator {
            return new WsaaAuthenticator((array) $app['config']->get('facturas'));
        });
        $this->app->bind(ArcaClient::class, function ($app): ArcaClient {
            $config = (array) $app['config']->get('facturas');
            return new ArcaClient($config, new WsaaAuthenticator($config));
        });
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
