<?php

declare(strict_types=1);

namespace Pabloperez38\Facturas;

final class Constants
{
    public const VOUCHER_TYPES = [
        'FACTURA_A' => 1,
        'NOTA_DEBITO_A' => 2,
        'NOTA_CREDITO_A' => 3,
        'FACTURA_B' => 6,
        'NOTA_DEBITO_B' => 7,
        'NOTA_CREDITO_B' => 8,
        'FACTURA_C' => 11,
        'NOTA_DEBITO_C' => 12,
        'NOTA_CREDITO_C' => 13,
        'FACTURA_E' => 19,
        'NOTA_DEBITO_E' => 20,
        'NOTA_CREDITO_E' => 21,
    ];

    public const DOCUMENT_TYPES = ['CUIT' => 80, 'DNI' => 96, 'CONSUMIDOR_FINAL' => 99];

    public const RECEIVER_VAT_CONDITIONS = [
        'RESPONSABLE_INSCRIPTO' => 1,
        'EXENTO' => 4,
        'CONSUMIDOR_FINAL' => 5,
        'MONOTRIBUTISTA' => 6,
        'IVA_NO_ALCANZADO' => 15,
    ];

    public const CONCEPT_TYPES = ['PRODUCTOS' => 1, 'SERVICIOS' => 2, 'PRODUCTOS_Y_SERVICIOS' => 3];

    public const ISSUER_CONDITION_IDS = [
        'responsable_inscripto' => 1,
        'monotributo' => 6,
        'exento' => 4,
        'no_alcanzado' => 15,
    ];

    public const ISO_CURRENCIES = ['ARS' => 'ARS', 'USD' => 'USD'];

    public const CURRENCY_IDS = ['ARS' => 'PES', 'USD' => 'DOL'];

    public const VAT_RATES = [
        '0' => 3,
        '2.5' => 9,
        '5' => 8,
        '10.5' => 4,
        '21' => 5,
        '27' => 6,
    ];

    private function __construct()
    {
    }
}
