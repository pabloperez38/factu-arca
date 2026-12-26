<?php

declare(strict_types=1);

namespace LaPyme\Facturas;

use LaPyme\Facturas\Exceptions\ArcaConfigurationException;
use LaPyme\Facturas\Services\WsaaAuthenticator;

/**
 * Creates an isolated ARCA client for one tenant.
 *
 * Tenant credentials must be supplied explicitly; they are never read from
 * another tenant's runtime state.
 */
final class ArcaClientFactory
{
    public function forTenant(string $tenantId, array $credentials, array $options = []): ArcaClient
    {
        if (trim($tenantId) === '') {
            throw new ArcaConfigurationException('El identificador del tenant es obligatorio.');
        }

        foreach (['tax_id', 'certificate', 'private_key', 'environment'] as $field) {
            if (! isset($credentials[$field]) || ! is_string($credentials[$field]) || trim($credentials[$field]) === '') {
                throw new ArcaConfigurationException("Falta la credencial tenant {$field}.");
            }
        }

        $base = (array) config('facturas', []);
        $config = array_replace($base, $options, $credentials);
        $config['cache_store'] = 'database';
        $config['cache_connection'] = $options['cache_connection'] ?? 'tenant';
        $config['cache_table'] = $options['cache_table'] ?? 'cache';
        $config['cache_lock_table'] = $options['cache_lock_table'] ?? 'cache_locks';
        $config['cache_prefix'] = 'facturas:tenant:'.hash('sha256', $tenantId).':';

        return new ArcaClient($config, new WsaaAuthenticator($config));
    }
}
