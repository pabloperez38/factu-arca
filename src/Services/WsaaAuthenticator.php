<?php

declare(strict_types=1);

namespace Pabloperez38\Facturas\Services;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Pabloperez38\Facturas\Exceptions\ArcaConfigurationException;
use Pabloperez38\Facturas\Exceptions\ArcaSoapFaultException;

final class WsaaAuthenticator
{
    /** @var array<string, array{token: string, sign: string, expiresAt: int}> */
    private array $memory = [];

    public function __construct(private readonly array $config) {}

    /** @return array{token: string, sign: string, expiresAt: int} */
    public function credentials(string $service, bool $forceRefresh = false): array
    {
        $certificate = (string) ($this->config['certificate'] ?? '');
        $privateKey = (string) ($this->config['private_key'] ?? '');
        if ($certificate === '' || $privateKey === '') {
            throw new ArcaConfigurationException('ARCA_CERTIFICATE_PEM y ARCA_PRIVATE_KEY_PEM son obligatorios.');
        }

        $environment = (string) ($this->config['environment'] ?? '');
        if (! in_array($environment, ['test', 'production'], true)) {
            throw new ArcaConfigurationException('ARCA_ENVIRONMENT debe ser test o production.');
        }

        $key = (string) ($this->config['cache_prefix'] ?? 'facturas:').'wsaa:'.hash('sha256', implode('|', [
            $environment,
            $service,
            hash('sha256', $certificate),
        ]));
        if (! $forceRefresh && $this->valid($this->memory[$key] ?? null)) {
            return $this->memory[$key];
        }

        $cache = $this->cacheRepository();
        if ($forceRefresh) {
            // Keep the previous valid ticket available as a safe fallback if
            // WSAA answers coe.alreadyAuthenticated during the forced login.
            unset($this->memory[$key]);
        } else {
            $stored = $this->readStored($cache, $key);
            if ($this->valid($stored)) {
                return $this->memory[$key] = $stored;
            }
        }

        $lock = $cache->lock($key.':lock', 60);

        return $lock->block(10, function () use ($cache, $key, $service, $certificate, $privateKey, $forceRefresh): array {
            if (! $forceRefresh) {
                $stored = $this->readStored($cache, $key);
                if ($this->valid($stored)) {
                    return $this->memory[$key] = $stored;
                }
            }

            try {
                $credentials = $this->requestCredentials($service, $certificate, $privateKey);
            } catch (ArcaSoapFaultException $exception) {
                if ($exception->faultCode !== 'ns1:coe.alreadyAuthenticated'
                    && $exception->faultCode !== 'coe.alreadyAuthenticated') {
                    throw $exception;
                }

                $stored = $this->readStored($cache, $key);
                if ($this->valid($stored)) {
                    return $this->memory[$key] = $stored;
                }

                throw new ArcaConfigurationException(
                    'WSAA informó coe.alreadyAuthenticated pero no hay un ticket vigente compartido. Configurá un cache compartido para workers concurrentes.',
                    previous: $exception,
                );
            }

            $ttl = max(1, $credentials['expiresAt'] - time() - 60);
            $cache->put($key, Crypt::encryptString(json_encode($credentials, JSON_THROW_ON_ERROR)), $ttl);

            return $this->memory[$key] = $credentials;
        });
    }

    private function requestCredentials(string $service, string $certificate, string $privateKey): array
    {
        $ticket = $this->loginTicket($service);
        $cms = $this->signTicket($ticket, $certificate, $privateKey);
        $result = (new SoapTransport($this->config))->execute('wsaa', 'loginCms', ['in0' => $cms]);
        $ticketXml = $this->findValue($result, 'loginCmsReturn');
        if (! is_string($ticketXml) || $ticketXml === '') {
            throw new \RuntimeException('La respuesta de WSAA no incluyó loginCmsReturn.');
        }

        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (stripos($ticketXml, '<!DOCTYPE') !== false
                || ! $document->loadXML($ticketXml, LIBXML_NONET | LIBXML_NOBLANKS)) {
                throw new \RuntimeException('WSAA devolvió un ticket XML inválido.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new \DOMXPath($document);
        $token = $xpath->query('//*[local-name()="credentials"]/*[local-name()="token"]')?->item(0)?->textContent;
        $sign = $xpath->query('//*[local-name()="credentials"]/*[local-name()="sign"]')?->item(0)?->textContent;
        $expires = $xpath->query('//*[local-name()="header"]/*[local-name()="expirationTime"]')?->item(0)?->textContent;
        $expiration = $expires ? strtotime($expires) : false;
        if (! is_string($token) || $token === '' || ! is_string($sign) || $sign === '' || $expiration === false) {
            throw new \RuntimeException('WSAA devolvió un ticket con campos obligatorios incompletos.');
        }

        return ['token' => $token, 'sign' => $sign, 'expiresAt' => $expiration];
    }

    private function loginTicket(string $service): string
    {
        $now = time();
        $timezone = new \DateTimeZone('America/Argentina/Buenos_Aires');
        $start = (new \DateTimeImmutable('@'.($now - 300)))
            ->setTimezone($timezone)
            ->format('Y-m-d\TH:i:sP');
        $end = (new \DateTimeImmutable('@'.($now + 300)))
            ->setTimezone($timezone)
            ->format('Y-m-d\TH:i:sP');
        $id = (string) random_int(0, 4_294_967_295);

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<loginTicketRequest version="1.0"><header><uniqueId>'.$id.'</uniqueId>'
            .'<generationTime>'.$start.'</generationTime><expirationTime>'.$end
            .'</expirationTime></header><service>'.htmlspecialchars($service, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            .'</service></loginTicketRequest>';
    }

    private function signTicket(string $ticket, string $certificate, string $privateKey): string
    {
        $input = tempnam(sys_get_temp_dir(), 'arca-ta-');
        $output = tempnam(sys_get_temp_dir(), 'arca-cms-');
        if ($input === false || $output === false) {
            if ($input !== false) {
                @unlink($input);
            }
            if ($output !== false) {
                @unlink($output);
            }
            throw new \RuntimeException('No se pudieron crear archivos temporales para firmar el ticket WSAA.');
        }

        try {
            if (file_put_contents($input, $ticket, LOCK_EX) === false
                || ! openssl_cms_sign(
                    $input,
                    $output,
                    $certificate,
                    $privateKey,
                    [],
                    OPENSSL_CMS_BINARY,
                    OPENSSL_ENCODING_DER,
                )) {
                throw new ArcaConfigurationException('No se pudo firmar el ticket WSAA; verificá el certificado y la clave privada.');
            }
            $signedData = file_get_contents($output);
            if ($signedData === false || $signedData === '') {
                throw new \RuntimeException('OpenSSL produjo un CMS WSAA vacío.');
            }

            return base64_encode($signedData);
        } finally {
            @unlink($input);
            @unlink($output);
        }
    }

    private function readStored(Repository $cache, string $key): ?array
    {
        $encrypted = $cache->get($key);
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $cache->forget($key);

            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function cacheRepository(): Repository
    {
        if (($this->config['cache_store'] ?? 'database') !== 'database') {
            throw new ArcaConfigurationException('La autenticación multitenant requiere cache database en la conexión tenant activa.');
        }

        return new Repository(new DatabaseStore(
            DB::connection((string) ($this->config['cache_connection'] ?? 'tenant')),
            (string) ($this->config['cache_table'] ?? 'cache'),
            (string) ($this->config['cache_prefix'] ?? ''),
            (string) ($this->config['cache_lock_table'] ?? 'cache_locks'),
        ));
    }

    private function valid(?array $credentials): bool
    {
        return isset($credentials['token'], $credentials['sign'], $credentials['expiresAt'])
            && is_string($credentials['token'])
            && is_string($credentials['sign'])
            && is_numeric($credentials['expiresAt'])
            && (int) $credentials['expiresAt'] > time() + 60;
    }

    private function findValue(mixed $value, string $name): mixed
    {
        if (! is_array($value)) {
            return null;
        }
        if (array_key_exists($name, $value)) {
            return $value[$name];
        }
        foreach ($value as $nested) {
            $found = $this->findValue($nested, $name);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
