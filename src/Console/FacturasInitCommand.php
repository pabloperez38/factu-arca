<?php

declare(strict_types=1);

namespace Pabloperez38\Facturas\Console;

use Illuminate\Console\Command;

final class FacturasInitCommand extends Command
{
    protected $signature = 'facturas:init {taxId? : CUIT de 11 dígitos} {--environment=test : test o production}';

    protected $description = 'Genera localmente una clave privada y un CSR para solicitar el certificado ARCA.';

    public function handle(): int
    {
        $taxId = preg_replace('/\D/', '', (string) ($this->argument('taxId') ?: $this->ask('CUIT de 11 dígitos')));
        if (! is_string($taxId) || ! preg_match('/^\d{11}$/', $taxId)) {
            $this->components->error('El CUIT debe tener 11 dígitos.');
            return self::INVALID;
        }
        $environment = (string) $this->option('environment');
        if (! in_array($environment, ['test', 'production'], true)) {
            $this->components->error('--environment debe ser test o production.');
            return self::INVALID;
        }
        $alias = trim((string) $this->ask('Nombre simbólico del certificado', 'facturas-'.$taxId));
        if ($alias === '') {
            $this->components->error('El alias no puede estar vacío.');
            return self::INVALID;
        }

        $base = getcwd().DIRECTORY_SEPARATOR.'arca-'.$environment;
        $keyPath = $base.'.key';
        $csrPath = $base.'.csr';
        if ((file_exists($keyPath) || file_exists($csrPath))
            && ! $this->confirm('Ya existe una clave o CSR. ¿Querés reemplazarlos?', false)) {
            $this->components->warn('No se modificaron archivos.');
            return self::FAILURE;
        }

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        if (! $key) {
            $this->components->error('OpenSSL no pudo generar la clave privada.');
            return self::FAILURE;
        }
        $subject = [
            'commonName' => $alias,
            'serialNumber' => 'CUIT '.$taxId,
            'countryName' => 'AR',
        ];
        $request = openssl_csr_new($subject, $key, ['digest_alg' => 'sha256']);
        if (! $request || ! openssl_pkey_export($key, $privateKey) || ! openssl_csr_export($request, $csr)) {
            $this->components->error('No se pudo crear el CSR. Revisá la extensión OpenSSL de PHP.');
            return self::FAILURE;
        }
        if (file_put_contents($keyPath, $privateKey, LOCK_EX) === false
            || file_put_contents($csrPath, $csr, LOCK_EX) === false) {
            $this->components->error('No se pudieron guardar la clave y el CSR en el directorio actual.');
            return self::FAILURE;
        }
        @chmod($keyPath, 0600);

        $this->components->info("Clave privada: {$keyPath}");
        $this->components->info("CSR: {$csrPath}");
        $this->line('Subí el CSR al servicio de certificados ARCA para emitir el certificado. No compartas la clave privada.');

        return self::SUCCESS;
    }
}
