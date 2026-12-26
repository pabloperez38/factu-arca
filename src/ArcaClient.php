<?php

declare(strict_types=1);

namespace LaPyme\Facturas;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use LaPyme\Facturas\Exceptions\ArcaConfigurationException;
use LaPyme\Facturas\Services\PadronService;
use LaPyme\Facturas\Services\SoapTransport;
use LaPyme\Facturas\Services\WsaaAuthenticator;

final class ArcaClient
{
    private readonly SoapTransport $soap;
    private readonly PadronService $padronService;

    public function __construct(
        private readonly array $config,
        private readonly WsaaAuthenticator $auth,
    ) {
        $this->validateConfig();
        $this->soap = new SoapTransport($config);
        $this->padronService = new PadronService($config, $auth, $this->soap);
    }

    /**
     * Issue one WSFE invoice. Money fields use integer minor units (centavos).
     *
     * @return array<string, mixed>
     */
    public function issue(array $input, array $options = []): array
    {
        $prepared = $this->derive($input);
        return $this->issuePrepared($prepared, $options, $input);
    }

    public function issueCreditNote(array $input, array $options = []): array
    {
        return $this->issueNote($input, true, $options);
    }

    public function issueDebitNote(array $input, array $options = []): array
    {
        return $this->issueNote($input, false, $options);
    }

    /**
     * Derive a fiscal request without network access, WSAA, or number allocation.
     *
     * @return array<string, mixed>
     */
    public function preview(array $input): array
    {
        $prepared = $this->derive($input);

        return [
            'voucherClass' => $prepared['voucherClass'],
            'voucherType' => $prepared['voucherType'],
            'date' => $prepared['date'],
            'header' => $prepared['header'],
            'amounts' => $prepared['amounts'],
            'request' => $prepared['request'],
        ];
    }

    private function hasVoucherNumberConflict(array $outcome): bool
    {
        foreach (($outcome['issues'] ?? []) as $issue) {
            if (is_array($issue) && (string) ($issue['Code'] ?? $issue['code'] ?? '') === '10016') {
                return true;
            }
        }

        return false;
    }

    private function issueNote(array $input, bool $credit, array $options): array
    {
        $coordinates = $input['for'] ?? null;
        if (! is_array($coordinates)) {
            throw new \InvalidArgumentException('for con salesPoint, voucherType y number es obligatorio.');
        }
        $original = $this->lookup($coordinates, $options);
        if ($original === null) {
            throw new \InvalidArgumentException('ARCA no encontró el comprobante original de la nota.');
        }
        $originalType = (int) $original['voucherType'];
        $class = match ($originalType) {
            1, 2, 3 => 'A',
            6, 7, 8 => 'B',
            11, 12, 13 => 'C',
            default => throw new \InvalidArgumentException('Las notas Laravel actuales solo admiten comprobantes WSFE ordinarios.'),
        };
        $noteType = match ([$class, $credit]) {
            ['A', true] => Constants::VOUCHER_TYPES['NOTA_CREDITO_A'],
            ['A', false] => Constants::VOUCHER_TYPES['NOTA_DEBITO_A'],
            ['B', true] => Constants::VOUCHER_TYPES['NOTA_CREDITO_B'],
            ['B', false] => Constants::VOUCHER_TYPES['NOTA_DEBITO_B'],
            ['C', true] => Constants::VOUCHER_TYPES['NOTA_CREDITO_C'],
            default => Constants::VOUCHER_TYPES['NOTA_DEBITO_C'],
        };
        $all = ($input['all'] ?? false) === true;
        if (! $credit && $all) {
            throw new \InvalidArgumentException('Una nota de débito requiere items o amounts explícitos; all no está permitido.');
        }
        if ($all && (isset($input['items']) || isset($input['amounts']))) {
            throw new \InvalidArgumentException('all:true es excluyente con items y amounts.');
        }
        if (! $all && ! isset($input['items']) && ! isset($input['amounts'])) {
            throw new \InvalidArgumentException('La nota requiere items, amounts o all:true para acreditar todo.');
        }

        $raw = $original['raw'];
        $conditionId = is_numeric($raw['CondicionIVAReceptorId'] ?? null)
            ? (int) $raw['CondicionIVAReceptorId']
            : null;
        $condition = match ($conditionId) {
            1 => 'responsable_inscripto',
            4 => 'exento',
            5 => 'consumidor_final',
            6 => 'monotributo',
            15 => 'no_alcanzado',
            default => $input['to']['condition'] ?? null,
        };
        if ($condition === null) {
            throw new \InvalidArgumentException('El original no informa la condición IVA; indicá to.condition.');
        }
        $documentType = (int) ($original['documentType'] ?? 99);
        $documentNumber = (string) ($original['documentNumber'] ?? '0');
        $receiver = ['condition' => $condition];
        if ($documentType === 80 && $documentNumber !== '') {
            $receiver['cuit'] = $documentNumber;
        } elseif ($documentType === 96 && $documentNumber !== '') {
            $receiver['dni'] = $documentNumber;
        }

        $noteInput = [
            'issuer' => $class === 'C' ? 'monotributo' : 'responsable_inscripto',
            'salesPoint' => $input['salesPoint'] ?? $coordinates['salesPoint'],
            'to' => $receiver,
            'date' => $input['date'] ?? $this->todayInBuenosAires(),
            'currency' => ['id' => $original['currencyId'] ?? 'PES'],
            'exchangeRate' => $original['exchangeRate'] ?? '1',
            'concept' => match ((int) ($original['concept'] ?? 1)) {
                2 => 'services',
                3 => 'products_and_services',
                default => 'products',
            },
            '_voucherType' => $noteType,
            '_associatedVouchers' => [[
                'Tipo' => $originalType,
                'PtoVta' => (int) $original['salesPoint'],
                'Nro' => (int) $original['number'],
                'Cuit' => (int) ($options['representedTaxId'] ?? $this->config['tax_id']),
                ...(! empty($original['date']) ? ['CbteFch' => str_replace('-', '', $original['date'])] : []),
            ]],
        ];
        if ($all) {
            $noteInput['amounts'] = [
                'net' => $original['netAmount'],
                'vat' => $original['vatAmount'],
                'exempt' => $original['exemptAmount'],
                'untaxed' => $original['untaxedAmount'],
                'vatRates' => $this->originalVatRates($raw),
            ];
            $noteInput['total'] = $original['totalAmount'];
            $noteInput['taxes'] = $this->originalTaxes($raw);
        } else {
            foreach (['items', 'amounts', 'total', 'taxes'] as $field) {
                if (array_key_exists($field, $input)) {
                    $noteInput[$field] = $input[$field];
                }
            }
        }
        if (isset($input['service'])) {
            $noteInput['service'] = $input['service'];
        } elseif ((int) ($original['concept'] ?? 1) !== 1) {
            $from = $raw['FchServDesde'] ?? null;
            $to = $raw['FchServHasta'] ?? null;
            $due = $raw['FchVtoPago'] ?? null;
            if ($from && $to && $due) {
                $noteInput['service'] = [
                    'from' => $this->date($from),
                    'to' => $this->date($to),
                    'dueDate' => max($this->date($due), $noteInput['date']),
                ];
            }
        }

        $prepared = $this->derive($noteInput);
        if ($prepared['amounts']['sentTotal'] > $original['totalAmount']) {
            throw new \InvalidArgumentException('El total de la nota no puede superar el total del comprobante original.');
        }
        $prepared['voucherType'] = $noteType;
        $prepared['detail']['CbtesAsoc'] = ['CbteAsoc' => $noteInput['_associatedVouchers']];
        $prepared['request'] = $prepared['detail'];
        return $this->issuePrepared($prepared, $options, $input);
    }

    private function issuePrepared(array $prepared, array $options, array $sourceInput): array
    {
        $idempotencyKey = $options['idempotencyKey'] ?? null;
        if ($idempotencyKey !== null && (! is_string($idempotencyKey) || $idempotencyKey === '' || strlen($idempotencyKey) > 255)) {
            throw new \InvalidArgumentException('idempotencyKey debe tener entre 1 y 255 caracteres.');
        }
        if ($idempotencyKey === null) {
            throw new \InvalidArgumentException(
                'idempotencyKey es obligatorio para emitir comprobantes. Usá una clave estable por operación comercial y reutilizala en cada reintento.'
            );
        }

        $this->assertSafeReservationStore();

        $sequenceLock = ($this->config['cache_prefix'] ?? 'facturas:').'sequence:'.hash('sha256', implode('|', [
            $this->config['environment'],
            $this->config['tax_id'],
            $prepared['salesPoint'],
            $prepared['voucherType'],
        ]));
        $sequencePendingKey = $sequenceLock.':pending';
        $cache = $this->cacheRepository();
        $lockSeconds = max(300, ((int) ($this->config['timeout'] ?? 30) * 3) + 120);

        return $cache->lock($sequenceLock, $lockSeconds)->block(30, function () use ($prepared, $options, $idempotencyKey, $sourceInput, $cache, $lockSeconds, $sequencePendingKey): array {
            $reservationKey = $this->reservationKey($idempotencyKey);
            return $cache->lock($reservationKey.':lock', $lockSeconds)->block(30, function () use ($prepared, $options, $idempotencyKey, $sourceInput, $reservationKey): array {
            $sequencePendingKey = $this->sequencePendingKey($prepared['salesPoint'], $prepared['voucherType']);
            $fingerprint = hash('sha256', json_encode([
                'input' => $this->canonicalize($sourceInput),
                'representedTaxId' => (string) ($options['representedTaxId'] ?? $this->config['tax_id']),
                'number' => $options['number'] ?? null,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $record = $this->readReservation($reservationKey);
            if ($record !== null) {
                if (! hash_equals((string) ($record['fingerprint'] ?? ''), $fingerprint)) {
                    throw new \InvalidArgumentException('La idempotencyKey ya fue usada con datos fiscales distintos.');
                }
                if (($record['state'] ?? null) === 'not_sent') {
                    // WSAA failed before FECAESolicitar was transmitted. Reuse
                    // the same reserved number and idempotency key safely.
                    $number = (int) $record['number'];
                    $prepared = $record['prepared'];
                } elseif (in_array($record['state'] ?? null, ['authorized', 'rejected', 'conflict'], true)
                    && is_array($record['outcome'] ?? null)) {
                    if ($record['state'] !== 'conflict') {
                        $this->clearSequencePending($sequencePendingKey, $reservationKey);
                    }

                    return $record['outcome'];
                }

                // An existing reservation means an earlier attempt may have
                // reached ARCA. Even a successful "not found" lookup is not
                // proof that it is safe to send again: WSFE may be eventually
                // consistent. Keep the sequence blocked for explicit recovery.
                if (($record['state'] ?? null) !== 'not_sent') {
                    // Any previous attempt that may have reached WSFE is only
                    // recoverable, never automatically re-issued.
                    $reconciled = $this->reconcileReservation($record, $options);
                    if (in_array($reconciled['kind'] ?? null, ['authorized', 'rejected', 'conflict'], true)) {
                        $record['state'] = $reconciled['kind'];
                        $record['outcome'] = $reconciled;
                        $this->writeReservation($reservationKey, $record);
                        if ($reconciled['kind'] !== 'conflict') {
                            $this->clearSequencePending($sequencePendingKey, $reservationKey);
                        }
                    }
                    return $reconciled;
                }
            } else {
                $pendingReservationKey = $this->readSequencePending($sequencePendingKey);
                if ($pendingReservationKey !== null) {
                    if ($pendingReservationKey === $reservationKey) {
                        $this->clearSequencePending($sequencePendingKey, $reservationKey);
                    } else {
                        $pending = $this->readReservation($pendingReservationKey);
                        if ($pending === null) {
                            throw new ArcaConfigurationException('Hay un marcador de emisión sin su reserva cifrada. No se asignará otro número; verificá el cache compartido antes de continuar.');
                        }
                        if (in_array($pending['state'] ?? null, ['authorized', 'rejected', 'conflict'], true)
                            && is_array($pending['outcome'] ?? null)) {
                            $pendingOutcome = $pending['outcome'];
                        } else {
                            $pendingOutcome = $this->reconcileReservation($pending, $options);
                            if (in_array($pendingOutcome['kind'] ?? null, ['authorized', 'rejected', 'conflict'], true)) {
                                $pending['state'] = $pendingOutcome['kind'];
                                $pending['outcome'] = $pendingOutcome;
                                $this->writeReservation($pendingReservationKey, $pending);
                            }
                        }
                        if (($pendingOutcome['kind'] ?? null) === 'authorized'
                            || ($pendingOutcome['kind'] ?? null) === 'rejected') {
                            $this->clearSequencePending($sequencePendingKey, $pendingReservationKey);
                        } elseif (($pendingOutcome['kind'] ?? null) === 'conflict') {
                            return $pendingOutcome;
                        } else {
                            return $this->blockedOutcome($pending);
                        }
                    }
                }
                $number = isset($options['number'])
                    ? $this->positiveInteger($options['number'], 'number')
                    : $this->lastAuthorized([
                        'salesPoint' => $prepared['salesPoint'],
                        'voucherType' => $prepared['voucherType'],
                    ], $options) + 1;
                $record = [
                    'fingerprint' => $fingerprint,
                    'salesPoint' => $prepared['salesPoint'],
                    'voucherType' => $prepared['voucherType'],
                    'number' => $number,
                    'prepared' => $prepared,
                    'idempotencyKey' => $idempotencyKey,
                    'representedTaxId' => (string) ($options['representedTaxId'] ?? $this->config['tax_id']),
                    'state' => 'pending',
                ];
                $this->writeSequencePending($sequencePendingKey, $reservationKey);
                $this->writeReservation($reservationKey, $record);
            }

            // Persist the transition before the network request. If the worker
            // dies during SOAP I/O, the next attempt knows this number may
            // already have reached ARCA and must reconcile it first.
            $record['state'] = 'sending';
            $record['attempts'] = (int) ($record['attempts'] ?? 0) + 1;
            $record['lastAttemptAt'] = gmdate(DATE_ATOM);
            $this->writeReservation($reservationKey, $record);

            $outcome = $this->authorize($prepared, $number, $options);
            if ($outcome['kind'] === 'indeterminate') {
                $record['state'] = 'indeterminate';
                $this->writeReservation($reservationKey, $record);
                $outcome = $this->reconcileReservation($record, $options);
            }
            $numberConflict = $this->hasVoucherNumberConflict($outcome);
            $record['state'] = $numberConflict ? 'indeterminate' : $outcome['kind'];
            if (in_array($outcome['kind'], ['authorized', 'rejected', 'conflict'], true) && ! $numberConflict) {
                $record['outcome'] = $outcome;
                if ($outcome['kind'] !== 'conflict') {
                    $this->clearSequencePending($sequencePendingKey, $reservationKey);
                }
            }
            $this->writeReservation($reservationKey, $record);

            return $outcome;
            });
        });
    }

    private function matchesRecoveredVoucher(array $found, array $record, array $prepared): bool
    {
        $matches = (int) ($found['voucherType'] ?? 0) === (int) $record['voucherType']
            && (int) ($found['salesPoint'] ?? 0) === (int) $record['salesPoint']
            && (int) ($found['number'] ?? 0) === (int) $record['number']
            && (string) ($found['date'] ?? '') === (string) $prepared['date']
            && (int) ($found['concept'] ?? -1) === (int) $prepared['header']['concept']
            && (int) ($found['documentType'] ?? -1) === (int) $prepared['header']['documentType']
            && (string) ($found['documentNumber'] ?? '') === (string) $prepared['header']['documentNumber']
            && (int) ($found['receiverVatConditionId'] ?? -1) === (int) $prepared['header']['receiverVatConditionId']
            && (string) ($found['currencyId'] ?? '') === (string) $prepared['currencyId']
            && (float) ($found['exchangeRate'] ?? 0) === (float) $prepared['exchangeRate']
            && (int) ($found['totalAmount'] ?? -1) === (int) $prepared['amounts']['sentTotal']
            && (int) ($found['netAmount'] ?? -1) === $this->pesosToMinor($prepared['detail']['ImpNeto'] ?? 0)
            && (int) ($found['vatAmount'] ?? -1) === $this->pesosToMinor($prepared['detail']['ImpIVA'] ?? 0)
            && (int) ($found['exemptAmount'] ?? -1) === $this->pesosToMinor($prepared['detail']['ImpOpEx'] ?? 0)
            && (int) ($found['untaxedAmount'] ?? -1) === $this->pesosToMinor($prepared['detail']['ImpTotConc'] ?? 0)
            && (int) ($found['taxAmount'] ?? -1) === $this->pesosToMinor($prepared['detail']['ImpTrib'] ?? 0);

        return $matches;
    }

    private function reconcileReservation(array $record, array $options): array
    {
        // Always reconcile under the CUIT captured when this reservation was
        // created. A caller must not be able to redirect recovery to another
        // represented taxpayer.
        $options['representedTaxId'] = (string) ($record['representedTaxId'] ?? $this->config['tax_id']);
        $coordinates = [
            'salesPoint' => (int) $record['salesPoint'],
            'voucherType' => (int) $record['voucherType'],
            'number' => (int) $record['number'],
        ];
        try {
            $found = $this->lookup($coordinates, $options);
        } catch (\Throwable $exception) {
            return [
                'kind' => 'indeterminate',
                'attempted' => $coordinates,
                'attempt' => ['reason' => 'lookup_failed'],
                'lookup' => ['kind' => 'failed', 'error' => $exception->getMessage()],
            ];
        }
        if ($found === null) {
            return [
                'kind' => 'indeterminate',
                'attempted' => $coordinates,
                'attempt' => ['reason' => 'not_found_yet'],
                'lookup' => ['kind' => 'not_found', 'message' => 'La consulta no encontró el comprobante. Esto no habilita un reenvío automático.'],
            ];
        }

        $prepared = $record['prepared'];
        $raw = $found['raw'] ?? [];
        $matches = $this->matchesRecoveredVoucher($found, $record, $prepared);
        if (! $matches) {
            return [
                'kind' => 'conflict',
                'attempted' => $coordinates,
                'attempt' => ['reason' => 'incomplete_response'],
                'found' => $found,
                'reason' => 'El número reservado está ocupado por un comprobante cuya identidad fiscal no coincide.',
            ];
        }

        $cae = (string) ($found['cae'] ?? '');
        $voucher = [
            ...$coordinates,
            'voucherClass' => $prepared['voucherClass'],
            'date' => $prepared['date'],
            'header' => $prepared['header'],
            'cae' => $cae,
            'caeExpiry' => $found['caeExpiry'] ?? null,
            'amounts' => $prepared['amounts'],
        ];
        try {
            $voucher['qr'] = $this->qrUrl([
                ...$coordinates,
                'taxId' => $options['representedTaxId'] ?? $this->config['tax_id'],
                'date' => $prepared['date'],
                'total' => $prepared['amounts']['sentTotal'],
                'currency' => $prepared['currencyId'],
                'exchangeRate' => $prepared['exchangeRate'],
                'cae' => $cae,
                'document' => [
                    'type' => $prepared['receiver']['documentType'],
                    'number' => $prepared['receiver']['documentNumber'],
                ],
            ]);
        } catch (\InvalidArgumentException) {
            // Return the fiscal authorization even when its CAE cannot be encoded as a QR.
        }

        return [
            'kind' => 'authorized',
            'recoveredByMatch' => true,
            'voucher' => $voucher,
            'attempt' => ['kind' => 'indeterminate', 'reason' => 'incomplete_response'],
            'lookup' => $found,
        ];
    }

    private function reservationKey(string $idempotencyKey): string
    {
        return ($this->config['cache_prefix'] ?? 'facturas:').'reservation:'.hash('sha256', implode('|', [
            $this->config['environment'],
            $this->config['tax_id'],
            $idempotencyKey,
        ]));
    }

    private function sequencePendingKey(int $salesPoint, int $voucherType): string
    {
        return ($this->config['cache_prefix'] ?? 'facturas:').'sequence:'.hash('sha256', implode('|', [
            $this->config['environment'],
            $this->config['tax_id'],
            $salesPoint,
            $voucherType,
        ])).':pending';
    }

    private function readSequencePending(string $key): ?string
    {
        $encrypted = $this->cacheRepository()->get($key);
        return is_string($encrypted) ? Crypt::decryptString($encrypted) : null;
    }

    private function writeSequencePending(string $key, string $reservationKey): void
    {
        $this->cacheRepository()->forever($key, Crypt::encryptString($reservationKey));
    }

    private function clearSequencePending(string $key, string $reservationKey): void
    {
        if ($this->readSequencePending($key) === $reservationKey) {
            $this->cacheRepository()->forget($key);
        }
    }

    private function blockedOutcome(array $record): array
    {
        return [
            'kind' => 'indeterminate',
            'attempted' => [
                'salesPoint' => (int) $record['salesPoint'],
                'voucherType' => (int) $record['voucherType'],
                'number' => (int) $record['number'],
            ],
            'attempt' => ['reason' => 'blocked'],
            'lookup' => [
                'kind' => 'blocked',
                'by' => (string) ($record['idempotencyKey'] ?? '[reserva sin clave]'),
                'byTaxId' => (string) ($record['representedTaxId'] ?? $this->config['tax_id']),
            ],
        ];
    }

    private function canonicalize(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(fn ($item) => is_array($item) ? $this->canonicalize($item) : $item, $value);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = $this->canonicalize($item);
            }
        }
        unset($item);
        ksort($value);

        return $value;
    }

    private function readReservation(string $key): ?array
    {
        $encrypted = Cache::store($this->config['cache_store'] ?? null)->get($key);
        if (! is_string($encrypted)) {
            return null;
        }

        $record = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        return is_array($record) ? $record : null;
    }

    private function writeReservation(string $key, array $record): void
    {
        Cache::store($this->config['cache_store'] ?? null)->forever(
            $key,
            Crypt::encryptString(json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        );
    }

    private function originalVatRates(array $raw): array
    {
        $iva = $raw['Iva']['AlicIva'] ?? [];
        $rates = [];
        foreach (is_array($iva) && array_is_list($iva) ? $iva : [$iva] as $rate) {
            if (! is_array($rate)) {
                continue;
            }
            $rates[] = [
                'id' => (int) ($rate['Id'] ?? 0),
                'base' => $this->pesosToMinor($rate['BaseImp'] ?? 0),
                'amount' => $this->pesosToMinor($rate['Importe'] ?? 0),
            ];
        }

        return array_values(array_filter($rates, static fn ($rate) => $rate['id'] > 0));
    }

    private function originalTaxes(array $raw): array
    {
        $tribute = $raw['Tributos']['Tributo'] ?? [];
        $taxes = [];
        foreach (is_array($tribute) && array_is_list($tribute) ? $tribute : [$tribute] as $tax) {
            if (! is_array($tax) || ! is_numeric($tax['Id'] ?? null)) {
                continue;
            }
            $taxes[] = [
                'id' => (int) $tax['Id'],
                'description' => (string) ($tax['Desc'] ?? ''),
                'base' => $this->pesosToMinor($tax['BaseImp'] ?? 0),
                'rate' => (float) ($tax['Alic'] ?? 0),
                'amount' => $this->pesosToMinor($tax['Importe'] ?? 0),
            ];
        }

        return $taxes;
    }

    private function pesosToMinor(mixed $value): int
    {
        if (! is_numeric($value)) {
            return 0;
        }
        $text = number_format((float) $value, 2, '.', '');
        [$whole, $fraction] = explode('.', $text);

        return ((int) $whole * 100) + (int) $fraction;
    }

    /** @return array<string, mixed>|null */
    public function lookup(array $coordinates, array $options = []): ?array
    {
        $salesPoint = $this->positiveInteger($coordinates['salesPoint'] ?? null, 'salesPoint');
        $voucherType = $this->positiveInteger($coordinates['voucherType'] ?? null, 'voucherType');
        $number = $this->positiveInteger($coordinates['number'] ?? null, 'number');
        $credentials = $this->auth->credentials('wsfe', (bool) ($options['forceRefresh'] ?? false));
        $response = $this->soap->execute('wsfe', 'FECompConsultar', [
            'Auth' => $this->authNode($credentials, $options['representedTaxId'] ?? null),
            'FeCompConsReq' => [
                'CbteNro' => $number,
                'PtoVta' => $salesPoint,
                'CbteTipo' => $voucherType,
            ],
        ]);
        $detail = $this->find($response, 'ResultGet');
        if (! is_array($detail)) {
            $errors = $this->allByKey($response, 'Err');
            if ($this->hasErrorCode($errors, '602')) {
                return null;
            }
            if ($errors !== []) {
                throw new \RuntimeException('ARCA rechazó la consulta: '.$this->errorSummary($errors));
            }

            throw new \RuntimeException('La respuesta de FECompConsultar no incluyó ResultGet ni un código de comprobante inexistente.');
        }

        return $this->summary($detail, $salesPoint, $voucherType, $number);
    }

    /** @return int Last authorized voucher number, or zero. */
    public function lastAuthorized(array $sequence, array $options = []): int
    {
        $salesPoint = $this->positiveInteger($sequence['salesPoint'] ?? null, 'salesPoint');
        $voucherType = $this->positiveInteger($sequence['voucherType'] ?? null, 'voucherType');
        $credentials = $this->auth->credentials('wsfe', (bool) ($options['forceRefresh'] ?? false));
        $response = $this->soap->execute('wsfe', 'FECompUltimoAutorizado', [
            'Auth' => $this->authNode($credentials, $options['representedTaxId'] ?? null),
            'PtoVta' => $salesPoint,
            'CbteTipo' => $voucherType,
        ]);
        $number = $this->find($response, 'CbteNro');

        return is_numeric($number) ? (int) $number : 0;
    }

    public function recover(string $idempotencyKey, array $options = []): array
    {
        $reservationKey = $this->reservationKey($idempotencyKey);
        $record = $this->readReservation($reservationKey);
        if ($record === null) {
            throw new \InvalidArgumentException('No existe una reserva local para esa idempotencyKey.');
        }
        $sequenceLock = ($this->config['cache_prefix'] ?? 'facturas:').'sequence:'.hash('sha256', implode('|', [
            $this->config['environment'],
            $this->config['tax_id'],
            $record['salesPoint'],
            $record['voucherType'],
        ]));
        $cache = Cache::store($this->config['cache_store'] ?? null);

        return $cache->lock($sequenceLock, 300)->block(30, function () use ($cache, $reservationKey, $options): array {
            return $cache->lock($reservationKey.':lock', 300)->block(30, function () use ($reservationKey, $options): array {
                $current = $this->readReservation($reservationKey);
                if ($current === null) {
                    throw new \InvalidArgumentException('La reserva no está disponible en el cache compartido.');
                }
                if (in_array($current['state'] ?? null, ['authorized', 'rejected', 'conflict'], true)
                    && is_array($current['outcome'] ?? null)) {
                    return $current['outcome'];
                }

                $outcome = $this->reconcileReservation($current, $options);
                if (in_array($outcome['kind'] ?? null, ['authorized', 'rejected', 'conflict'], true)) {
                    $current['state'] = $outcome['kind'];
                    $current['outcome'] = $outcome;
                    $this->writeReservation($reservationKey, $current);
                    if ($outcome['kind'] !== 'conflict') {
                        $this->clearSequencePending(
                            $this->sequencePendingKey((int) $current['salesPoint'], (int) $current['voucherType']),
                            $reservationKey,
                        );
                    }
                }

                return $outcome;
            });
        });
    }

    public function check(): array
    {
        try {
            $this->auth->credentials('wsfe');
        } catch (\Throwable $exception) {
            return [
                'configuration' => ['status' => 'ok'],
                'wsaa' => ['status' => 'failed', 'message' => $exception->getMessage()],
                'wsfe' => ['status' => 'skipped', 'message' => 'No se consultó WSFE porque WSAA falló.'],
            ];
        }
        try {
            $status = $this->soap->execute('wsfe', 'FEDummy', []);
        } catch (\Throwable $exception) {
            return [
                'configuration' => ['status' => 'ok'],
                'wsaa' => ['status' => 'ok'],
                'wsfe' => ['status' => 'failed', 'message' => $exception->getMessage()],
            ];
        }

        return [
            'configuration' => ['status' => 'ok'],
            'wsaa' => ['status' => 'ok'],
            'wsfe' => [
                'status' => 'ok',
                'appServer' => $this->find($status, 'AppServer'),
                'databaseServer' => $this->find($status, 'DbServer'),
                'authenticationServer' => $this->find($status, 'AuthServer'),
            ],
        ];
    }

    public function padron(): PadronService
    {
        return $this->padronService;
    }

    public function config(): array
    {
        return [
            'taxId' => (string) $this->config['tax_id'],
            'environment' => (string) $this->config['environment'],
            'timeout' => (int) ($this->config['timeout'] ?? 30),
        ];
    }

    public function qrUrl(array $voucher): string
    {
        $payload = $this->qrPayload($voucher);

        return 'https://www.arca.gob.ar/fe/qr/?p='.base64_encode(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function qrPayload(array $voucher): array
    {
        $taxId = $this->digits($voucher['taxId'] ?? $this->config['tax_id'], 'taxId', 11, 11);
        $date = $this->date($voucher['date'] ?? null);
        $salesPoint = $this->positiveInteger($voucher['salesPoint'] ?? null, 'salesPoint');
        $voucherType = $this->positiveInteger($voucher['voucherType'] ?? null, 'voucherType');
        $number = $this->positiveInteger($voucher['number'] ?? null, 'number');
        $totalMinor = $this->minorUnits($voucher['total'] ?? null, 'total');
        $currency = strtoupper((string) ($voucher['currency'] ?? 'PES'));
        if (! preg_match('/^[A-Z0-9]{3}$/', $currency)) {
            throw new \InvalidArgumentException('currency debe ser el código ARCA de 3 caracteres.');
        }
        $rate = $currency === 'PES' ? 1 : (float) ($voucher['exchangeRate'] ?? 0);
        if (! is_finite($rate) || $rate <= 0) {
            throw new \InvalidArgumentException('exchangeRate debe ser positivo para monedas distintas de PES.');
        }
        $cae = $this->digits($voucher['cae'] ?? null, 'cae', 14, 14);
        $payload = [
            'ver' => 1,
            'fecha' => $date,
            'cuit' => (int) $taxId,
            'ptoVta' => $salesPoint,
            'tipoCmp' => $voucherType,
            'nroCmp' => $number,
            'importe' => $totalMinor / 100,
            'moneda' => $currency,
            'ctz' => $rate,
        ];
        if (isset($voucher['document'])) {
            $payload['tipoDocRec'] = $this->positiveOrZeroInteger($voucher['document']['type'] ?? null, 'document.type');
            $payload['nroDocRec'] = (int) $this->digits($voucher['document']['number'] ?? null, 'document.number', 1, 20);
        }
        $payload['tipoCodAut'] = ($voucher['authorization'] ?? 'CAE') === 'CAEA' ? 'A' : 'E';
        $payload['codAut'] = (int) $cae;

        return $payload;
    }

    /** @return array<string, mixed> */
    private function derive(array $input): array
    {
        $issuer = $this->condition($input['issuer'] ?? null, true);
        $receiverInput = $input['to'] ?? null;
        if (! is_array($receiverInput) || ! array_key_exists('condition', $receiverInput)) {
            throw new \InvalidArgumentException('to.condition es obligatorio.');
        }
        $receiverCondition = $this->condition($receiverInput['condition'], false);
        $salesPoint = $this->positiveInteger($input['salesPoint'] ?? null, 'salesPoint');
        if ($salesPoint > 99998) {
            throw new \InvalidArgumentException('salesPoint debe estar entre 1 y 99998.');
        }

        $class = match ($issuer) {
            'responsable_inscripto' => in_array($receiverCondition, ['responsable_inscripto', 'monotributo'], true) ? 'A' : 'B',
            default => 'C',
        };
        $voucherType = $input['_voucherType'] ?? match ($class) {
            'A' => Constants::VOUCHER_TYPES['FACTURA_A'],
            'B' => Constants::VOUCHER_TYPES['FACTURA_B'],
            default => Constants::VOUCHER_TYPES['FACTURA_C'],
        };
        $receiver = $this->receiver($receiverInput, $receiverCondition);
        $date = $this->date($input['date'] ?? $this->todayInBuenosAires());
        $conceptName = $input['concept'] ?? (isset($input['service']) ? 'services' : 'products');
        $concept = match ($conceptName) {
            'products' => 1,
            'services' => 2,
            'products_and_services' => 3,
            default => throw new \InvalidArgumentException('concept debe ser products, services o products_and_services.'),
        };
        $this->assertVoucherDateWindow($date, $concept);
        $currencyInput = $input['currency'] ?? 'ARS';
        $currencyId = is_array($currencyInput) ? (string) ($currencyInput['id'] ?? '') : match ($currencyInput) {
            'ARS' => 'PES',
            'USD' => 'DOL',
            default => throw new \InvalidArgumentException('currency debe ser ARS, USD o { id: código ARCA }.'),
        };
        if (! preg_match('/^[A-Z0-9]{3}$/', strtoupper($currencyId))) {
            throw new \InvalidArgumentException('El id de currency debe tener 3 caracteres ARCA.');
        }
        $currencyId = strtoupper($currencyId);
        $exchangeRate = (string) ($input['exchangeRate'] ?? ($currencyId === 'PES' ? '1' : ''));
        if (! is_numeric($exchangeRate) || (float) $exchangeRate <= 0) {
            throw new \InvalidArgumentException('exchangeRate positivo y explícito es obligatorio para moneda extranjera.');
        }

        [$net, $vat, $exempt, $untaxed, $vatRates] = $this->calculateAmounts($input, $class);
        $taxes = $input['taxes'] ?? [];
        if (! is_array($taxes)) {
            throw new \InvalidArgumentException('taxes debe ser una lista.');
        }
        $taxTotal = 0;
        $tributeRows = [];
        foreach ($taxes as $tax) {
            $base = $this->minorUnits($tax['base'] ?? null, 'taxes.base');
            $amount = $this->minorUnits($tax['amount'] ?? null, 'taxes.amount');
            $taxTotal += $amount;
            $tributeRows[] = [
                'Id' => $this->positiveInteger($tax['id'] ?? null, 'taxes.id'),
                ...(! empty($tax['description']) ? ['Desc' => (string) $tax['description']] : []),
                'BaseImp' => $this->money($base),
                'Alic' => $this->decimalRate($tax['rate'] ?? null, 'taxes.rate'),
                'Importe' => $this->money($amount),
            ];
        }
        $calculatedTotal = $net + $vat + $exempt + $untaxed + $taxTotal;
        $sentTotal = isset($input['total']) ? $this->minorUnits($input['total'], 'total') : $calculatedTotal;
        if ($class === 'C' && $sentTotal !== $calculatedTotal) {
            throw new \InvalidArgumentException('Para comprobantes clase C, total debe coincidir con los importes.');
        }
        if ($sentTotal < 0 || $net < 0 || $vat < 0) {
            throw new \InvalidArgumentException('Los importes no pueden ser negativos.');
        }
        $vatAdjustment = $sentTotal - $calculatedTotal;
        if ($vatAdjustment !== 0) {
            if ($vatRates === [] || abs($vatAdjustment) > count($vatRates)) {
                throw new \InvalidArgumentException('total solo puede ajustar hasta un centavo por alícuota IVA.');
            }
            $step = $vatAdjustment > 0 ? 1 : -1;
            for ($index = 0; $index < abs($vatAdjustment); $index++) {
                $rateIndex = $index;
                if ($step < 0 && $vatRates[$rateIndex]['amount'] <= 0) {
                    throw new \InvalidArgumentException('El ajuste de total no puede producir IVA negativo.');
                }
                $vatRates[$rateIndex]['amount'] += $step;
                $vat += $step;
            }
        }
        if ($receiverCondition === 'consumidor_final'
            && $receiver['documentType'] === Constants::DOCUMENT_TYPES['CONSUMIDOR_FINAL']
            && $sentTotal * (float) $exchangeRate >= 1_000_000_000) {
            throw new \InvalidArgumentException('Para importes de ARS 10.000.000 o más, el consumidor final debe identificarse con CUIT o DNI.');
        }

        $dateCompact = str_replace('-', '', $date);
        $detail = [
            'Concepto' => $concept,
            'DocTipo' => $receiver['documentType'],
            'DocNro' => $receiver['documentNumber'],
            'CbteDesde' => null,
            'CbteHasta' => null,
            'CbteFch' => $dateCompact,
            'ImpTotal' => $this->money($sentTotal),
            'ImpTotConc' => $this->money($untaxed),
            'ImpNeto' => $this->money($net),
            'ImpOpEx' => $this->money($exempt),
            'ImpIVA' => $this->money($vat),
            'ImpTrib' => $this->money($taxTotal),
            'MonId' => $currencyId,
            'MonCotiz' => $exchangeRate,
            'CondicionIVAReceptorId' => $receiver['conditionId'],
        ];
        if ($vatRates !== []) {
            $detail['Iva'] = ['AlicIva' => array_map(fn ($rate) => [
                'Id' => $rate['id'],
                'BaseImp' => $this->money($rate['base']),
                'Importe' => $this->money($rate['amount']),
            ], $vatRates)];
        }
        if ($tributeRows !== []) {
            $detail['Tributos'] = ['Tributo' => $tributeRows];
        }
        $serviceDates = null;
        if (isset($input['service'])) {
            $service = $input['service'];
            if ($concept === 1 || ! is_array($service)) {
                throw new \InvalidArgumentException('service requiere concept services o products_and_services y fechas from, to y dueDate.');
            }
            $serviceFrom = $this->date($service['from'] ?? null);
            $serviceTo = $this->date($service['to'] ?? null);
            $paymentDueDate = $this->date($service['dueDate'] ?? null);
            if ($serviceTo < $serviceFrom || $paymentDueDate < $date) {
                throw new \InvalidArgumentException('service.to debe ser igual o posterior a service.from y service.dueDate no puede preceder a date.');
            }
            $serviceDates = [$serviceFrom, $serviceTo, $paymentDueDate];
            $detail['FchServDesde'] = str_replace('-', '', $serviceFrom);
            $detail['FchServHasta'] = str_replace('-', '', $serviceTo);
            $detail['FchVtoPago'] = str_replace('-', '', $paymentDueDate);
        } elseif ($concept !== 1) {
            throw new \InvalidArgumentException('service con from, to y dueDate es obligatorio para conceptos de servicios.');
        }
        if (isset($input['dueDate']) && ! isset($input['service'])) {
            $dueDate = $this->date($input['dueDate']);
            if ($dueDate < $date) {
                throw new \InvalidArgumentException('dueDate no puede preceder a date.');
            }
            $detail['FchVtoPago'] = str_replace('-', '', $dueDate);
        }
        if (isset($input['_associatedVouchers'])) {
            $detail['CbtesAsoc'] = ['CbteAsoc' => $input['_associatedVouchers']];
        }
        if (isset($input['optionalFields'])) {
            $detail['Opcionales'] = ['Opcional' => $input['optionalFields']];
        }

        return [
            'salesPoint' => $salesPoint,
            'voucherType' => $voucherType,
            'voucherClass' => $class,
            'date' => $date,
            'currencyId' => $currencyId,
            'exchangeRate' => $exchangeRate,
            ...($serviceDates === null ? [] : [
                'serviceStartDate' => $serviceDates[0],
                'serviceEndDate' => $serviceDates[1],
                'paymentDueDate' => $serviceDates[2],
            ]),
            'receiver' => $receiver,
            'header' => [
                'concept' => $concept,
                'documentType' => $receiver['documentType'],
                'documentNumber' => (string) $receiver['documentNumber'],
                'receiverVatConditionId' => $receiver['conditionId'],
                'currencyId' => $currencyId,
                'exchangeRate' => $exchangeRate,
            ],
            'amounts' => [
                'computedTotal' => $calculatedTotal,
                'sentTotal' => $sentTotal,
                'vatAdjustment' => $vatAdjustment,
            ],
            'detail' => $detail,
            'request' => $detail,
        ];
    }

    private function calculateAmounts(array $input, string $class): array
    {
        if (isset($input['amounts'])) {
            $amounts = $input['amounts'];
            $net = $this->minorUnits($amounts['net'] ?? null, 'amounts.net');
            $vat = $this->minorUnits($amounts['vat'] ?? 0, 'amounts.vat');
            $exempt = $this->minorUnits($amounts['exempt'] ?? 0, 'amounts.exempt');
            $untaxed = $this->minorUnits($amounts['untaxed'] ?? 0, 'amounts.untaxed');
            $rates = [];
            foreach (($amounts['vatRates'] ?? []) as $rate) {
                $rates[] = [
                    'id' => $this->positiveInteger($rate['id'] ?? null, 'amounts.vatRates.id'),
                    'base' => $this->minorUnits($rate['base'] ?? null, 'amounts.vatRates.base'),
                    'amount' => $this->minorUnits($rate['amount'] ?? null, 'amounts.vatRates.amount'),
                ];
            }
            if ($class !== 'C' && $vat > 0 && $rates === []) {
                throw new \InvalidArgumentException('amounts.vatRates es obligatorio cuando amounts.vat es mayor que cero.');
            }
            return [$net, $vat, $exempt, $untaxed, $rates];
        }

        $items = $input['items'] ?? null;
        if (! is_array($items) || $items === []) {
            throw new \InvalidArgumentException('items o amounts es obligatorio y no puede estar vacío.');
        }
        $net = 0;
        $vat = 0;
        $exempt = 0;
        $untaxed = 0;
        $rates = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new \InvalidArgumentException('Cada item debe ser un array.');
            }
            if ($class === 'C') {
                $amount = $this->minorUnits($item['amount'] ?? null, 'items.amount');
                $net += $amount;
                continue;
            }
            $rate = $item['vat'] ?? null;
            if ($rate === 'exempt') {
                $exempt += $this->minorUnits($item['amount'] ?? $item['net'] ?? $item['gross'] ?? null, 'items.amount');
                continue;
            }
            if ($rate === 'untaxed') {
                $untaxed += $this->minorUnits($item['amount'] ?? $item['net'] ?? $item['gross'] ?? null, 'items.amount');
                continue;
            }
            $numericRate = $this->decimalRate($rate, 'items.vat');
            $rateId = $this->vatRateId($numericRate);
            if (isset($item['gross'])) {
                $gross = $this->minorUnits($item['gross'], 'items.gross');
                $base = (int) round($gross * 100 / (100 + (float) $numericRate), 0, PHP_ROUND_HALF_EVEN);
            } else {
                $base = $this->minorUnits($item['net'] ?? null, 'items.net');
            }
            $lineVat = (int) round($base * (float) $numericRate / 100, 0, PHP_ROUND_HALF_EVEN);
            if (! isset($rates[$rateId])) {
                $rates[$rateId] = ['id' => $rateId, 'base' => 0, 'amount' => 0];
            }
            $rates[$rateId]['base'] += $base;
            $rates[$rateId]['amount'] += $lineVat;
        }
        foreach ($rates as $rate) {
            $net += $rate['base'];
            $vat += $rate['amount'];
        }

        return [$net, $vat, $exempt, $untaxed, array_values($rates)];
    }

    private function authorize(array $prepared, int $number, array $options): array
    {
        $coordinates = [
            'salesPoint' => $prepared['salesPoint'],
            'voucherType' => $prepared['voucherType'],
            'number' => $number,
        ];
        $detail = $prepared['detail'];
        $detail['CbteDesde'] = $number;
        $detail['CbteHasta'] = $number;
        try {
            // WSAA authentication happens before the authorization request.
            // If it fails here, WSFE has not received this voucher.
            $credentials = $this->auth->credentials('wsfe', (bool) ($options['forceRefresh'] ?? false));
        } catch (\Throwable $exception) {
            return [
                'kind' => 'not_sent',
                'attempted' => $coordinates,
                'attempt' => ['reason' => 'wsaa_authentication_failed', 'message' => $exception->getMessage()],
                'retryable' => true,
            ];
        }

        try {
            $response = $this->soap->execute('wsfe', 'FECAESolicitar', [
                'Auth' => $this->authNode($credentials, $options['representedTaxId'] ?? null),
                'FeCAEReq' => [
                    'FeCabReq' => [
                        'CantReg' => 1,
                        'PtoVta' => $coordinates['salesPoint'],
                        'CbteTipo' => $coordinates['voucherType'],
                    ],
                    'FeDetReq' => ['FECAEDetRequest' => $detail],
                ],
            ]);
        } catch (\Throwable $exception) {
            return [
                'kind' => 'indeterminate',
                'attempted' => $coordinates,
                'attempt' => ['reason' => 'transport_or_authentication_failure', 'message' => $exception->getMessage()],
            ];
        }

        $result = $this->find($response, 'FECAEDetResponse');
        if (is_array($result) && ($result['Resultado'] ?? null) === 'A') {
            $cae = (string) ($result['CAE'] ?? '');
            $expiry = $this->date($result['CAEFchVto'] ?? null);
            $qr = null;
            try {
                $qr = $this->qrUrl([
                    ...$coordinates,
                    'taxId' => $options['representedTaxId'] ?? $this->config['tax_id'],
                    'date' => $prepared['date'],
                    'total' => $prepared['amounts']['sentTotal'],
                    'currency' => $prepared['currencyId'],
                    'exchangeRate' => $prepared['exchangeRate'],
                    'cae' => $cae,
                    'document' => [
                        'type' => $prepared['receiver']['documentType'],
                        'number' => $prepared['receiver']['documentNumber'],
                    ],
                ]);
            } catch (\InvalidArgumentException) {
                // Keep the fiscal authorization even when its CAE cannot form a QR payload.
            }
            $voucher = [
                ...$coordinates,
                'voucherClass' => $prepared['voucherClass'],
                'date' => $prepared['date'],
                'header' => $prepared['header'],
                'cae' => $cae,
                'caeExpiry' => $expiry,
                'amounts' => $prepared['amounts'],
                ...($qr === null ? [] : ['qr' => $qr]),
            ];
            return [
                'kind' => 'authorized',
                'recoveredByMatch' => false,
                'voucher' => $voucher,
                'authorization' => $result,
            ];
        }

        $errors = $this->allByKey($result ?? $response, 'Err');
        if (is_array($result) && ($result['Resultado'] ?? null) === 'R') {
            return [
                'kind' => 'rejected',
                'attempted' => $coordinates,
                'issues' => $errors,
                'authorization' => $result,
            ];
        }

        return [
            'kind' => 'indeterminate',
            'attempted' => $coordinates,
            'attempt' => ['reason' => 'incomplete_response'],
        ];
    }

    private function receiver(array $to, string $condition): array
    {
        $conditionId = match ($condition) {
            'responsable_inscripto' => 1,
            'exento' => 4,
            'consumidor_final' => 5,
            'monotributo' => 6,
            'no_alcanzado' => 15,
        };
        if (isset($to['document'])) {
            $documentType = $this->positiveOrZeroInteger($to['document']['type'] ?? null, 'to.document.type');
            $documentNumber = $this->digits($to['document']['number'] ?? null, 'to.document.number', 1, 20);
        } elseif (isset($to['cuit'])) {
            $documentType = 80;
            $documentNumber = $this->digits($to['cuit'], 'to.cuit', 11, 11);
        } elseif (isset($to['dni'])) {
            $documentType = 96;
            $documentNumber = $this->digits($to['dni'], 'to.dni', 1, 8);
        } elseif ($condition === 'consumidor_final') {
            $documentType = 99;
            $documentNumber = '0';
        } else {
            throw new \InvalidArgumentException('to.cuit es obligatorio para receptores que no sean consumidor final.');
        }

        return [
            'documentType' => $documentType,
            'documentNumber' => $documentNumber,
            'conditionId' => $conditionId,
        ];
    }

    private function authNode(array $credentials, string|int|null $representedTaxId): array
    {
        $taxId = $this->digits($representedTaxId ?? $this->config['tax_id'], 'representedTaxId', 11, 11);

        return ['Token' => $credentials['token'], 'Sign' => $credentials['sign'], 'Cuit' => (int) $taxId];
    }

    private function summary(array $raw, int $salesPoint, int $voucherType, int $number): array
    {
        $amount = fn (string $key): int => is_numeric($raw[$key] ?? null) ? (int) round((float) $raw[$key] * 100) : 0;
        $currencyId = (string) ($raw['MonId'] ?? 'PES');

        return [
            'salesPoint' => $salesPoint,
            'voucherType' => $voucherType,
            'number' => $number,
            'date' => isset($raw['CbteFch']) ? $this->date($raw['CbteFch']) : null,
            'documentType' => isset($raw['DocTipo']) ? (int) $raw['DocTipo'] : null,
            'documentNumber' => isset($raw['DocNro']) ? (string) $raw['DocNro'] : null,
            'concept' => isset($raw['Concepto']) ? (int) $raw['Concepto'] : null,
            'receiverVatConditionId' => isset($raw['CondicionIVAReceptorId']) ? (int) $raw['CondicionIVAReceptorId'] : null,
            'currencyId' => $currencyId,
            'exchangeRate' => isset($raw['MonCotiz']) ? (string) $raw['MonCotiz'] : null,
            'totalAmount' => $amount('ImpTotal'),
            'netAmount' => $amount('ImpNeto'),
            'vatAmount' => $amount('ImpIVA'),
            'exemptAmount' => $amount('ImpOpEx'),
            'untaxedAmount' => $amount('ImpTotConc'),
            'taxAmount' => $amount('ImpTrib'),
            'cae' => isset($raw['CodAutorizacion']) ? (string) $raw['CodAutorizacion'] : (isset($raw['CAE']) ? (string) $raw['CAE'] : null),
            'caeExpiry' => isset($raw['FchVto']) ? $this->date($raw['FchVto']) : null,
            'raw' => $raw,
        ];
    }

    private function condition(mixed $condition, bool $issuer): string
    {
        $map = [
            'responsable_inscripto' => 1,
            'monotributo' => 6,
            'exento' => 4,
            'no_alcanzado' => 15,
            'consumidor_final' => 5,
        ];
        if (is_int($condition) || (is_string($condition) && ctype_digit($condition))) {
            $id = (int) $condition;
            if ($issuer) {
                $id = match ($id) { 1 => 1, 6 => 6, 4 => 4, 15 => 15, default => -1 };
            } elseif (! in_array($id, [1, 4, 5, 6, 15], true)) {
                $id = -1;
            }
            $condition = array_search($id, $map, true);
        }
        if (! is_string($condition) || ! isset($map[$condition]) || ($issuer && $condition === 'consumidor_final')) {
            throw new \InvalidArgumentException(($issuer ? 'issuer' : 'to.condition').' no es una condición ARCA soportada.');
        }

        return $condition;
    }

    private function vatRateId(string $rate): int
    {
        foreach (Constants::VAT_RATES as $percent => $id) {
            if ((float) $percent === (float) $rate) {
                return $id;
            }
        }
        throw new \InvalidArgumentException('Alícuota IVA no soportada: '.$rate);
    }

    private function decimalRate(mixed $value, string $field): string
    {
        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
            throw new \InvalidArgumentException("{$field} debe ser un porcentaje numérico entre 0 y 100.");
        }

        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }

    private function minorUnits(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 0) {
            throw new \InvalidArgumentException("{$field} debe ser un entero no negativo en centavos.");
        }

        return $value;
    }

    private function positiveInteger(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 1) {
            throw new \InvalidArgumentException("{$field} debe ser un entero positivo.");
        }

        return $value;
    }

    private function positiveOrZeroInteger(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 0) {
            throw new \InvalidArgumentException("{$field} debe ser un entero no negativo.");
        }

        return $value;
    }

    private function digits(mixed $value, string $field, int $min, int $max): string
    {
        $text = (string) $value;
        if (! preg_match('/^\d{'.$min.','.$max.'}$/', $text)) {
            throw new \InvalidArgumentException("{$field} debe contener entre {$min} y {$max} dígitos.");
        }

        return $text;
    }

    private function date(mixed $value): string
    {
        $text = (string) $value;
        if (preg_match('/^\d{8}$/', $text)) {
            $text = substr($text, 0, 4).'-'.substr($text, 4, 2).'-'.substr($text, 6, 2);
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if (! $date || $date->format('Y-m-d') !== $text) {
            throw new \InvalidArgumentException('La fecha debe ser un día válido en formato YYYY-MM-DD o YYYYMMDD.');
        }

        return $text;
    }

    private function todayInBuenosAires(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('America/Argentina/Buenos_Aires')))->format('Y-m-d');
    }

    private function assertVoucherDateWindow(string $date, int $concept): void
    {
        $today = new \DateTimeImmutable($this->todayInBuenosAires(), new \DateTimeZone('America/Argentina/Buenos_Aires'));
        $voucherDate = new \DateTimeImmutable($date, new \DateTimeZone('America/Argentina/Buenos_Aires'));
        $days = $concept === 1 ? 5 : 10;
        $from = $today->modify("-{$days} days");
        $to = $today->modify("+{$days} days");
        if ($concept === 1) {
            $monthEnd = $today->modify('last day of this month');
            if ($to > $monthEnd) {
                $to = $monthEnd;
            }
        }
        if ($voucherDate < $from || $voucherDate > $to) {
            throw new \InvalidArgumentException("La fecha del comprobante debe estar entre {$from->format('Y-m-d')} y {$to->format('Y-m-d')} según la ventana WSFE.");
        }
    }

    private function money(int $minorUnits): string
    {
        return intdiv($minorUnits, 100).'.'.str_pad((string) ($minorUnits % 100), 2, '0', STR_PAD_LEFT);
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

    private function allByKey(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            return [];
        }
        $matches = [];
        if (array_key_exists($key, $value)) {
            $found = $value[$key];
            $matches = is_array($found) && array_is_list($found) ? $found : [$found];
        }
        foreach ($value as $nested) {
            if (is_array($nested)) {
                $matches = [...$matches, ...$this->allByKey($nested, $key)];
            }
        }

        return $matches;
    }

    private function hasErrorCode(array $errors, string $code): bool
    {
        foreach ($errors as $error) {
            if (is_array($error) && (string) ($error['Code'] ?? '') === $code) {
                return true;
            }
        }

        return false;
    }

    private function errorSummary(array $errors): string
    {
        return implode('; ', array_filter(array_map(static function ($error): ?string {
            if (! is_array($error)) {
                return null;
            }
            return trim((string) ($error['Msg'] ?? $error['message'] ?? ''));
        }, $errors)));
    }


    /**
     * Invoice reservations must survive worker restarts and coordinate every
     * application instance. File/array/memcached stores are not accepted.
     */
    /**
     * Build a database cache repository directly on the active tenant connection.
     * This deliberately bypasses Laravel's global cache store configuration so
     * long-lived workers cannot leak one tenant's cache connection into another.
     */
    private function cacheRepository(): CacheRepository
    {
        $connection = (string) ($this->config['cache_connection'] ?? 'tenant');
        $table = (string) ($this->config['cache_table'] ?? 'cache');
        $lockTable = (string) ($this->config['cache_lock_table'] ?? 'cache_locks');

        if ($connection === '' || $table === '' || $lockTable === '') {
            throw new ArcaConfigurationException('La conexión y las tablas de cache tenant deben estar configuradas.');
        }

        return new CacheRepository(new DatabaseStore(
            DB::connection($connection),
            $table,
            (string) ($this->config['cache_prefix'] ?? ''),
            $lockTable,
        ));
    }

    private function assertSafeReservationStore(): void
    {
        if (($this->config['cache_store'] ?? 'database') !== 'database') {
            throw new ArcaConfigurationException(
                'La emisión multitenant requiere cache_store=database sobre la conexión tenant activa. No se admite Redis ni cache global.'
            );
        }

        $connection = (string) ($this->config['cache_connection'] ?? 'tenant');
        try {
            $database = DB::connection($connection);
            $store = new DatabaseStore(
                $database,
                (string) ($this->config['cache_table'] ?? 'cache'),
                (string) ($this->config['cache_prefix'] ?? ''),
                (string) ($this->config['cache_lock_table'] ?? 'cache_locks'),
            );
            if (! $store instanceof \Illuminate\Contracts\Cache\LockProvider) {
                throw new ArcaConfigurationException('El cache de la base tenant no ofrece bloqueos atómicos.');
            }
            // Force connection resolution now, before any reservation or ARCA request.
            $database->getPdo();
        } catch (ArcaConfigurationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new ArcaConfigurationException(
                "No se pudo abrir la conexión de cache tenant [{$connection}]. Verificá que el tenant esté inicializado y tenga las tablas cache y cache_locks.",
                previous: $exception,
            );
        }
    }

    private function validateConfig(): void
    {
        foreach (['tax_id', 'certificate', 'private_key', 'environment'] as $field) {
            if (! isset($this->config[$field]) || ! is_string($this->config[$field])) {
                throw new ArcaConfigurationException("Falta configurar {$field} en config/facturas.php.");
            }
        }
        if (! preg_match('/^\d{11}$/', $this->config['tax_id'])) {
            throw new ArcaConfigurationException('ARCA_TAX_ID debe ser un CUIT de 11 dígitos.');
        }
        if (! str_starts_with($this->config['certificate'], '-----BEGIN CERTIFICATE-----')
            || ! preg_match('/^-----BEGIN (?:PRIVATE KEY|RSA PRIVATE KEY)-----/', $this->config['private_key'])) {
            throw new ArcaConfigurationException('El certificado y la clave privada deben estar en formato PEM sin cifrar.');
        }
        if (! in_array($this->config['environment'], ['test', 'production'], true)) {
            throw new ArcaConfigurationException('ARCA_ENVIRONMENT debe ser test o production.');
        }
    }
}
