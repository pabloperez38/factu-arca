<?php

declare(strict_types=1);

namespace Pabloperez38\Facturas\Facades;

use Illuminate\Support\Facades\Facade;
use Pabloperez38\Facturas\ArcaClient;

/**
 * @method static array issue(array $input, array $options = [])
 * @method static array preview(array $input)
 * @method static array issueCreditNote(array $input, array $options = [])
 * @method static array issueDebitNote(array $input, array $options = [])
 * @method static array recover(string $idempotencyKey, array $options = [])
 * @method static array|null lookup(array $coordinates, array $options = [])
 * @method static int lastAuthorized(array $sequence, array $options = [])
 * @method static array check()
 * @method static \Pabloperez38\Facturas\Services\PadronService padron()
 * @method static string qrUrl(array $voucher)
 * @method static array qrPayload(array $voucher)
 * @method static array config()
 *
 * @see ArcaClient
 */
final class Facturas extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ArcaClient::class;
    }
}
