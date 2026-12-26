# factu-arca

SDK de Laravel para integración directa con ARCA. No usa un proxy ni un
servicio alojado. Requiere PHP 8.4 y Laravel 13.

Esta primera versión del paquete incluye emisión doméstica por WSFE,
previsualización, notas de crédito y débito vinculadas a comprobantes ordinarios,
consulta de comprobantes, Padrón A5/A13, QR, autenticación WSAA y comandos
Artisan. WSFEX (exportaciones) y WSMTXCA no están implementados en este paquete
todavía.

## Instalación desde GitHub

Hasta que el paquete esté publicado en Packagist, agregá el repositorio VCS en
el `composer.json` de la aplicación:

```json
{
  "repositories": [
    { "type": "vcs", "url": "https://github.com/pabloperez38/factu-arca" }
  ]
}
```

Instalá la rama principal:

```bash
composer require pabloperez38/factu-arca:dev-main
php artisan vendor:publish --tag=facturas-config
```

Cuando haya una versión estable etiquetada, se podrá instalar con
`composer require pabloperez38/factu-arca:^1.0`.

Laravel descubre el proveedor automáticamente. Configurá `.env`:

```dotenv
ARCA_TAX_ID=20123456786
ARCA_CERTIFICATE_PEM="-----BEGIN CERTIFICATE-----..."
ARCA_PRIVATE_KEY_PEM="-----BEGIN PRIVATE KEY-----..."
ARCA_ENVIRONMENT=test
ARCA_TIMEOUT=30
```

Las claves privadas y certificados son secretos: no los subas al repositorio ni
los incluyas en logs. Empezá en homologación (`test`).

## Uso en aplicaciones multitenant

En aplicaciones con varios comercios, no uses la facade global `Facturas` para
operaciones de un tenant. La facade y el cliente predeterminado se conservan
para compatibilidad con instalaciones de un solo CUIT.

Resolvé `ArcaClientFactory` y creá un cliente nuevo con el identificador del
tenant y sus credenciales obtenidas desde el almacenamiento aislado de ese
comercio:

```php
use LaPyme\\Facturas\\ArcaClientFactory;

$client = app(ArcaClientFactory::class)->forTenant(
    tenantId: (string) tenant()->getTenantKey(),
    credentials: [
        'tax_id' => $configuracionArca->cuit,
        'certificate' => $configuracionArca->certificado,
        'private_key' => $configuracionArca->clave_privada,
        'environment' => $configuracionArca->ambiente === 'produccion'
            ? 'production'
            : 'test',
    ],
    options: [
        'timeout' => 30,
        'cache_store' => 'database', // Tablas cache/cache_locks dentro de la BD tenant activa.
    ],
);

$result = $client->issue($input, [
    'idempotencyKey' => 'venta:'.$sale->id,
]);
```

La fábrica no guarda clientes ni credenciales entre llamadas. Los certificados
y claves privadas deben obtenerse desde la configuración fiscal almacenada en
la base de datos del tenant activo y pasarse a la fábrica en cada resolución.
No se guardan en el cache ni se comparten entre comercios.

El prefijo de cache incluye un hash del identificador del tenant y se aplica a
tickets WSAA, reservas, secuencias y locks. Para emitir, el SDK acepta el store
`database` y verifica que implemente locks atómicos. En una aplicación
multitenant, configurá ese store para usar la conexión tenant activa (por
ejemplo, la conexión `tenant` de Stancl Tenancy), nunca la conexión central.

Las tablas `cache` y `cache_locks` deben existir en **cada base de datos tenant**.
Crealas mediante las migraciones de Laravel dentro del directorio de
migraciones tenant de tu aplicación y ejecutalas para todos los comercios.
La conexión `tenant` debe apuntar a la base del comercio activo antes de
resolver el cliente y efectuar la emisión. Así, tickets, reservas, secuencias
y bloqueos quedan físicamente dentro de esa base, sin compartirlos con otros
tenants ni modificar la base central.

Todos los workers que emitan para un mismo comercio deben conectarse a esa
misma base tenant. No limpies las tablas de cache mientras haya emisiones sin
conciliar. No pases credenciales de un comercio a otro ni uses la facade global
dentro de rutas o jobs multitenant.

## Generar clave y CSR

```bash
php artisan facturas:init 20123456786 --environment=test
```

El comando escribe `arca-test.key` y `arca-test.csr` en el directorio actual.
La clave privada no sale de la máquina. Presentá el CSR ante ARCA/AFIP y luego
guardá el certificado PEM emitido en `ARCA_CERTIFICATE_PEM`.

## Diagnóstico

```bash
php artisan facturas:check
```

Prueba configuración, WSAA y WSFE por separado, e indica la capa que falló.

## Emitir

Los importes son enteros en centavos. Para ARS 1.500,00, enviá `150000`.

```php
use LaPyme\Facturas\Facades\Facturas;

$result = Facturas::issue([
    'issuer' => 'monotributo',
    'salesPoint' => 3,
    'to' => ['condition' => 'consumidor_final'],
    'items' => [['amount' => 150_000]],
]);

if ($result['kind'] === 'authorized') {
    $voucher = $result['voucher'];
    // Guardá coordenadas, CAE y QR con tu venta.
} elseif ($result['kind'] === 'rejected') {
    report($result['issues']);
} else {
    // Indeterminate: conciliá antes de volver a emitir.
    report($result);
}
```

Para responsables inscriptos, expresá cada ítem con `net` o `gross` y una
alícuota `vat` (0, 2.5, 5, 10.5, 21 o 27). También se puede enviar un desglose
revisado mediante `amounts`:

```php
$preview = Facturas::preview([
    'issuer' => 'responsable_inscripto',
    'salesPoint' => 3,
    'to' => ['condition' => 'responsable_inscripto', 'cuit' => '20123456789'],
    'items' => [['net' => 10_000, 'vat' => 21]],
]);
```

`preview()` no autentica ni realiza I/O. `issue()` devuelve los resultados
fiscales como `authorized`, `rejected` o `indeterminate`; los errores de
configuración e input se lanzan antes de escribir.

### Reintentos idempotentes

Usá una clave estable por operación de negocio:

```php
$result = Facturas::issue($input, ['idempotencyKey' => 'venta:'.$sale->id]);
```

Las reservas y tickets WSAA se cifran con el encriptador de Laravel y se guardan
en el cache store configurado. Para emitir, solo se aceptan stores `redis` o
`database` con locks atómicos. Deben ser compartidos por todos los workers e
instancias; el cache `database` debe usar una conexión central. Redis debe tener
persistencia y no debe expulsar estas claves. La emisión toma un lock por
secuencia, persiste el número antes del envío y concilia un reintento con
`FECompConsultar`. No limpies las reservas mientras haya emisiones sin
conciliar. `recover($key)` consulta una reserva sin emitir de nuevo. Estas
garantías cubren los procesos que comparten el mismo cache store.

## Notas de crédito y débito

Las notas vinculadas consultan el original y derivan su clase. Una nota de
crédito puede ser parcial (`items` o `amounts`) o total (`all => true`):

```php
$creditNote = Facturas::issueCreditNote([
    'for' => ['salesPoint' => 3, 'voucherType' => 11, 'number' => 41],
    'items' => [['amount' => 50_000]],
], ['idempotencyKey' => 'devolucion:'.$refund->id]);
```

Las notas de débito requieren `items` o `amounts` explícitos. Las notas por
período, FCE y asociaciones múltiples no están incluidas en esta versión.

## Padrón y QR

```php
$taxpayer = Facturas::padron()->getTaxpayerDetails('20123456786');
$condition = $taxpayer['condition'] ?? null;

$qr = Facturas::qrUrl([
    'salesPoint' => 3,
    'voucherType' => 6,
    'number' => 41,
    'date' => '2026-12-26',
    'total' => 150_000,
    'cae' => '12345678901234',
    'document' => ['type' => 99, 'number' => '0'],
]);
```

El Padrón devuelve `null` cuando ARCA indica que no existe el contribuyente.
`condition` se incluye solo cuando las inscripciones activas permiten inferir
una única condición de IVA.

## Referencias exportadas

`LaPyme\Facturas\Constants` provee `VOUCHER_TYPES`, `DOCUMENT_TYPES`,
`RECEIVER_VAT_CONDITIONS`, `CONCEPT_TYPES` y `VAT_RATES`.

## Desarrollo local

```bash
composer validate --no-check-publish
composer test
```

No ejecutar pruebas de emisión contra homologación o producción: una
autorización exitosa crea un comprobante fiscal real.
