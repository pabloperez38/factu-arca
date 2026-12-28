<?php

declare(strict_types=1);

namespace Pabloperez38\Facturas\Console;

use Illuminate\Console\Command;
use Pabloperez38\Facturas\ArcaClient;
use Pabloperez38\Facturas\Exceptions\ArcaConfigurationException;

final class FacturasCheckCommand extends Command
{
    protected $signature = 'facturas:check';

    protected $description = 'Diagnostica configuración, login WSAA y disponibilidad WSFE.';

    public function handle(): int
    {
        try {
            $arca = app(ArcaClient::class);
        } catch (ArcaConfigurationException $exception) {
            $this->components->error('CONFIGURATION falló: '.$exception->getMessage());
            return self::FAILURE;
        }
        $report = $arca->check();
        foreach (['configuration', 'wsaa', 'wsfe'] as $layer) {
            $result = $report[$layer];
            if (($result['status'] ?? null) === 'ok') {
                $this->components->info(strtoupper($layer).' OK');
                continue;
            }
            if (($result['status'] ?? null) === 'skipped') {
                $this->components->warn(strtoupper($layer).' sin verificar: '.($result['message'] ?? ''));
                continue;
            }
            $this->components->error(strtoupper($layer).' falló: '.($result['message'] ?? 'error desconocido'));
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
