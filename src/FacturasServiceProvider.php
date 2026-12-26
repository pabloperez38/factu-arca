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

        $this->app->singleton(WsaaAuthenticator::class, function ($app): WsaaAuthenticator {
            return new WsaaAuthenticator((array) $app['config']->get('facturas'));
        });
        $this->app->singleton(ArcaClient::class, function ($app): ArcaClient {
            return new ArcaClient(
                (array) $app['config']->get('facturas'),
                $app->make(WsaaAuthenticator::class),
            );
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
