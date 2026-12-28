<?php

declare(strict_types=1);

namespace Pabloperez38\Facturas\Services;

use Pabloperez38\Facturas\Exceptions\ArcaSoapFaultException;

final class PadronService
{
    public function __construct(
        private readonly array $config,
        private readonly WsaaAuthenticator $auth,
        private readonly SoapTransport $soap,
    ) {}

    public function getTaxpayerDetails(string|int $taxId): ?array
    {
        $id = preg_replace('/\D/', '', (string) $taxId);

        if (! is_string($id) || ! preg_match('/^\d{11}$/', $id)) {
            throw new \InvalidArgumentException('El CUIT del Padrón debe tener 11 dígitos.');
        }

        try {
            $credentials = $this->auth->credentials('ws_sr_constancia_inscripcion');

            $response = $this->soap->execute('padron-a5', 'getPersona_v2', [
                'token' => $credentials['token'],
                'sign' => $credentials['sign'],
                'cuitRepresentada' => (int) $this->config['tax_id'],
                'idPersona' => (int) $id,
            ]);
        } catch (ArcaSoapFaultException $exception) {
            if (str_contains(mb_strtolower($exception->getMessage()), 'no existe')) {
                return null;
            }

            throw $exception;
        }

        $persona = $this->find($response, 'personaReturn');

        if (! is_array($persona)) {
            return null;
        }

        // ARCA puede devolver datos dentro de errorConstancia.
        $errorConstancia = $persona['errorConstancia'] ?? null;

        if (is_array($errorConstancia)) {
            $error = $this->firstString($errorConstancia, ['error']);

            $apellido = $this->firstString($errorConstancia, ['apellido']);
            $nombre = $this->firstString($errorConstancia, ['nombre']);

            $fullName = trim(($apellido ?? '') . ' ' . ($nombre ?? ''));

            return [
                'taxId' => (string) (
                    $this->firstString($errorConstancia, ['idPersona']) ?? $id
                ),
                'personType' => null,
                'name' => $fullName !== '' ? $fullName : null,
                'address' => null,
                'condition' => null,
                'taxes' => [],
                'activities' => [],
                'errors' => $error !== null ? [$error] : [],
                'raw' => $persona,
            ];
        }

        $general = $persona['datosGenerales'] ?? [];

        $taxes = $this->taxes($persona);
        $errors = $this->strings($this->find($persona, 'error'));

        foreach ($errors as $error) {
            $normalized = mb_strtolower(
                iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $error) ?: $error
            );

            if (
                str_contains($normalized, 'la clave solicitada no existe')
                || str_contains($normalized, 'no existe persona con ese id')
                || str_contains($normalized, 'persona no encontrada')
            ) {
                return null;
            }
        }

        $condition = $errors === [] ? $this->deriveCondition($taxes) : null;

        $address = $this->address($general['domicilioFiscal'] ?? null);

        $name = $this->firstString($general, ['razonSocial'])
            ?? trim(
                ($this->firstString($general, ['apellido']) ?? '')
                    . ' '
                    . ($this->firstString($general, ['nombre']) ?? '')
            );

        return [
            'taxId' => (string) (
                $this->find($persona, 'idPersona')
                ?? $this->find($general, 'idPersona')
                ?? $id
            ),
            'personType' => $this->firstString($general, ['tipoPersona'])
                ?? $this->firstString($persona, ['tipoPersona']),
            'name' => $name !== '' ? $name : null,
            'address' => $address,
            'condition' => $condition,
            'taxes' => $taxes,
            'activities' => $this->activities($persona),
            'errors' => $errors,
            'raw' => $persona,
        ];
    }

    public function getTaxIdByDocument(string|int $documentNumber): ?array
    {
        $number = preg_replace('/\D/', '', (string) $documentNumber);
        if (! is_string($number) || $number === '') {
            throw new \InvalidArgumentException('El número de documento no puede estar vacío.');
        }

        $credentials = $this->auth->credentials('ws_sr_padron_a13');
        $response = $this->soap->execute('padron-a13', 'getIdPersonaListByDocumento', [
            'token' => $credentials['token'],
            'sign' => $credentials['sign'],
            'cuitRepresentada' => (int) $this->config['tax_id'],
            'documento' => $number,
        ]);
        $result = $this->find($response, 'idPersonaListReturn');
        if ($result === null || $result === '') {
            return null;
        }
        $ids = $this->list($this->find($result, 'idPersona') ?? $result);

        return ['taxIds' => array_values(array_map('strval', $ids)), 'raw' => is_array($result) ? $result : ['idPersona' => $result]];
    }

    private function taxes(array $persona): array
    {
        $taxes = [];
        foreach (
            [
                ['general', 'datosRegimenGeneral'],
                ['monotributo', 'datosMonotributo'],
            ] as [$regime, $key]
        ) {
            $bucket = $persona[$key] ?? [];
            foreach ($this->list($bucket['impuesto'] ?? []) as $tax) {
                if (! is_array($tax) || ! is_numeric($tax['idImpuesto'] ?? null)) {
                    continue;
                }
                $taxes[] = [
                    'id' => (int) $tax['idImpuesto'],
                    'description' => $this->scalar($tax['descripcionImpuesto'] ?? null),
                    'state' => isset($tax['estadoImpuesto']) ? strtoupper(trim((string) $tax['estadoImpuesto'])) : null,
                    'regime' => $regime,
                ];
            }
        }

        return $taxes;
    }

    private function deriveCondition(array $taxes): ?string
    {
        $conditions = [];
        $mapping = [20 => 'monotributo', 30 => 'responsable_inscripto', 32 => 'exento', 34 => 'no_alcanzado'];
        foreach ($taxes as $tax) {
            $id = $tax['id'];
            if (isset($mapping[$id]) && ($tax['state'] === null || $tax['state'] === 'AC')) {
                $conditions[$mapping[$id]] = true;
            }
        }
        if ($conditions === []) {
            return 'consumidor_final';
        }

        return count($conditions) === 1 ? array_key_first($conditions) : null;
    }

    private function activities(array $persona): array
    {
        $activities = [];
        foreach (
            [
                ['general', 'datosRegimenGeneral', 'actividad'],
                ['monotributo', 'datosMonotributo', 'actividad'],
                ['monotributo', 'datosMonotributo', 'actividadMonotributista'],
            ] as [$regime, $bucketName, $activityName]
        ) {
            $bucket = $persona[$bucketName] ?? [];
            foreach ($this->list($bucket[$activityName] ?? []) as $activity) {
                if (! is_array($activity)) {
                    continue;
                }
                $digits = preg_replace('/\D/', '', (string) ($activity['idActividad'] ?? ''));
                if (! is_string($digits) || $digits === '' || (int) $digits === 0) {
                    continue;
                }
                $period = (string) ($activity['periodo'] ?? '');
                $activities[] = [
                    'id' => str_pad($digits, 6, '0', STR_PAD_LEFT),
                    'description' => $this->scalar($activity['descripcionActividad'] ?? null),
                    'order' => is_numeric($activity['orden'] ?? null) ? (int) $activity['orden'] : null,
                    'since' => preg_match('/^\d{6}$/', $period) ? substr($period, 0, 4) . '-' . substr($period, 4, 2) : null,
                    'regime' => $regime,
                ];
            }
        }

        return $activities;
    }

    private function address(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $address = array_filter([
            'street' => $this->scalar($raw['direccion'] ?? null),
            'city' => $this->scalar($raw['localidad'] ?? null),
            'postalCode' => $this->scalar($raw['codPostal'] ?? null),
            'provinceId' => is_numeric($raw['idProvincia'] ?? null) ? (int) $raw['idProvincia'] : null,
            'province' => $this->scalar($raw['descripcionProvincia'] ?? null),
        ], static fn($value) => $value !== null && $value !== '');

        return $address === [] ? null : $address;
    }

    private function find(mixed $value, string $key): mixed
    {
        if (! is_array($value)) {
            return null;
        }
        if (array_key_exists($key, $value)) {
            return $value[$key];
        }
        foreach ($value as $nested) {
            $found = $this->find($nested, $key);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function list(mixed $value): array
    {
        if (! is_array($value)) {
            return $value === null || $value === '' ? [] : [$value];
        }

        return array_is_list($value) ? $value : [$value];
    }

    private function strings(mixed $value): array
    {
        return array_values(array_filter(array_map(fn($item) => $this->scalar($item), $this->list($value))));
    }

    private function firstString(array $from, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $this->scalar($from[$key] ?? null);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function scalar(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $string = trim((string) $value);
        return $string !== '' ? $string : null;
    }
}
