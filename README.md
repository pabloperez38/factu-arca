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

Laravel registra el Service Provider mediante **Package Auto-Discovery**.
No necesitás agregarlo manualmente en `config/app.php`.

### Configuración para una instalación de un solo CUIT

Si la aplicación trabaja con un único contribuyente, podés configurar las
credenciales en el archivo `.env`:

```dotenv
ARCA_TAX_ID=20123456786
ARCA_CERTIFICATE_PEM="-----BEGIN CERTIFICATE-----..."
ARCA_PRIVATE_KEY_PEM="-----BEGIN PRIVATE KEY-----..."
ARCA_ENVIRONMENT=test
ARCA_TIMEOUT=30
```

Esta configuración es global para la aplicación. No la uses para guardar las
credenciales de varios comercios: las variables de entorno no se aíslan por
tenant. En instalaciones multitenant, seguí el apartado siguiente y almacená
las credenciales separadas para cada comercio.

No subas archivos `.env`, certificados ni claves privadas al repositorio.
Tampoco incluyas credenciales PEM en logs, excepciones, vistas o respuestas.
Empezá en homologación (`test`).

## Uso en aplicaciones multitenant

En aplicaciones con varios comercios, no uses la facade global `Facturas` para
operaciones de un tenant. La facade y el cliente predeterminado se conservan
para compatibilidad con instalaciones de un solo CUIT.

Resolvé `ArcaClientFactory` y creá un cliente nuevo con el identificador del
tenant y sus credenciales obtenidas desde el almacenamiento aislado de ese
comercio:

```php
use Pabloperez38\Facturas\ArcaClientFactory;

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
        'cache_connection' => 'tenant', // Conexión Stancl de la BD tenant activa.
    ],
);

$result = $client->issue($input, [
    'idempotencyKey' => 'venta:'.$sale->id,
]);
```

La fábrica no guarda clientes ni credenciales entre llamadas. Los certificados
y claves privadas deben obtenerse desde la configuración fiscal almacenada en
el almacenamiento aislado del tenant activo y pasarse a la fábrica en cada
resolución. El SDK no persiste estas credenciales ni cifra los campos de tu
modelo: esa responsabilidad corresponde a la aplicación que lo integra.

Por ejemplo, en Laravel podés cifrar los campos sensibles mediante encrypted
casts en el modelo de configuración fiscal:

```php
use Illuminate\\Database\\Eloquent\\Model;

class ConfiguracionArca extends Model
{
    protected function casts(): array
    {
        return [
            'certificado' => 'encrypted',
            'clave_privada' => 'encrypted',
        ];
    }
}
```

Guardá ambos valores PEM en columnas `TEXT` o `LONGTEXT` (el cifrado aumenta
su longitud). Al leer el modelo, Laravel descifra automáticamente los atributos;
pasá esos valores ya descifrados a `forTenant()`. La conexión tenant de Stancl
debe estar inicializada tanto al guardar como al recuperar el modelo. Protegé
también la clave `APP_KEY`, los backups y los permisos de acceso: sin la misma
`APP_KEY` no podrás descifrar los valores almacenados.

El SDK no guarda los certificados ni las claves privadas en el cache. El ticket
WSAA sí se almacena cifrado en el cache de la base de datos del tenant.

El SDK crea su propio `DatabaseStore` usando directamente la conexión `tenant`
activa de Stancl. No utiliza el cache global de Laravel ni cambia su configuración,
por lo que no deriva accidentalmente hacia la base central en workers persistentes.

Las tablas `cache` y `cache_locks` deben existir en **cada base de datos tenant**.
Crealas mediante migraciones Laravel dentro de `database/migrations/tenant` y
ejecutalas para todos los comercios. La conexión `tenant` debe estar inicializada
antes de crear el cliente y emitir. Tickets WSAA, reservas, secuencias y locks
quedan físicamente dentro de la base de ese comercio, sin tocar la base central.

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
use Pabloperez38\Facturas\Facades\Facturas;

$result = Facturas::issue([
    'issuer' => 'monotributo',
    'salesPoint' => 3,
    'to' => ['condition' => 'consumidor_final'],
    'items' => [['amount' => 150_000]],
], ['idempotencyKey' => 'venta:2026-000123']);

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

En aplicaciones multitenant, las reservas, los tickets WSAA y los locks
se almacenan exclusivamente en las tablas `cache` y `cache_locks` de la base
de datos tenant activa. Todos los workers que emitan para un mismo comercio
deben utilizar esa misma base tenant. La emisión reserva el número antes del
envío y utiliza `FECompConsultar` para conciliar reintentos. Si el resultado
queda indeterminado, recuperá la operación con `recover($key)` antes de
intentar cualquier nueva emisión. No limpies las tablas mientras existan
operaciones sin conciliar.

### Consultar y recuperar comprobantes

El cliente permite consultar un comprobante ya registrado en ARCA y consultar
el último número autorizado para un punto de venta y tipo de comprobante:

```php
$voucher = Facturas::lookup([
    'salesPoint' => 3,
    'voucherType' => 6,
    'number' => 41,
]);

$lastNumber = Facturas::lastAuthorized([
    'salesPoint' => 3,
    'voucherType' => 6,
]);
```

`lookup()` devuelve `null` si ARCA informa que el comprobante no existe.
En caso contrario devuelve sus datos normalizados, incluidos fecha, receptor,
moneda, importes y CAE cuando estén disponibles.

Si `issue()` devuelve `indeterminate`, no vuelvas a emitir con una clave nueva.
Primero recuperá la operación usando exactamente la misma clave de idempotencia:

```php
$result = Facturas::recover('venta:2026-000123');
```

La recuperación consulta ARCA y compara los datos fiscales del comprobante con
la reserva original. Puede devolver `authorized`, `rejected`, `conflict` o
mantener el resultado `indeterminate` si todavía no se puede conciliar.
Conservá la misma clave y no borres las tablas de cache mientras haya operaciones
sin resolver.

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

### Consulta de CUIT por documento

Además de consultar los datos de un CUIT mediante Padrón A5, el servicio permite
buscar CUIT asociados a un número de documento mediante Padrón A13:

```php
$matches = Facturas::padron()->getTaxIdByDocument('30123456');

$taxIds = $matches['taxIds'] ?? [];
```

`getTaxpayerDetails()` devuelve `null` cuando ARCA informa que la persona no
existe. Cuando hay datos, devuelve una estructura normalizada con `taxId`,
`personType`, `name`, `address`, `condition`, `taxes`, `activities`,
`errors` y la respuesta original en `raw`. La condición de IVA se informa
solo cuando puede inferirse sin ambigüedad a partir de las inscripciones.

`getTaxIdByDocument()` devuelve `null` si no hay coincidencias o un array con
`taxIds` y `raw` cuando ARCA devuelve resultados. La consulta utiliza el
servicio WSAA `ws_sr_padron_a13`; la consulta de datos fiscales utiliza
`ws_sr_constancia_inscripcion`.

### API principal

| Método | Función |
|---|---|
| `preview($input)` | Calcula y valida el comprobante sin autenticar ni conectarse a ARCA. |
| `issue($input, $options)` | Emite una factura A, B o C mediante WSFE. Exige `idempotencyKey`. |
| `issueCreditNote($input, $options)` | Emite una nota de crédito vinculada a un comprobante original. |
| `issueDebitNote($input, $options)` | Emite una nota de débito vinculada a un comprobante original. |
| `lookup($coordinates, $options)` | Consulta un comprobante en ARCA. |
| `lastAuthorized($sequence, $options)` | Consulta el último número autorizado. |
| `recover($idempotencyKey, $options)` | Concilia una emisión cuyo resultado quedó indeterminado. |
| `check()` | Diagnostica autenticación WSAA y disponibilidad WSFE. |
| `padron()` | Devuelve el servicio de consultas de Padrón A5 y A13. |
| `qrPayload($voucher)` / `qrUrl($voucher)` | Construye los datos o la URL del QR fiscal. |

### Alcance de esta versión

- **Incluido:** WSFE para comprobantes domésticos A, B y C; consulta de
  comprobantes; último número autorizado; notas de crédito y débito vinculadas
  a comprobantes ordinarios; autenticación WSAA; Padrón A5 y A13; QR fiscal;
  previsualización y comandos Artisan.
- **Limitaciones:** las notas se limitan a comprobantes ordinarios A, B y C.
  Las notas por período, FCE, asociaciones múltiples, WSFEX (exportaciones) y
  WSMTXCA no están implementados.
- **Importante:** el SDK no ejecuta una emisión real durante `preview()`.
  `issue()` sí puede crear un comprobante fiscal autorizado; probalo primero
  en homologación y no uses datos ficticios en producción.

## Referencias exportadas

`Pabloperez38\Facturas\Constants` provee `VOUCHER_TYPES`, `DOCUMENT_TYPES`,
`RECEIVER_VAT_CONDITIONS`, `CONCEPT_TYPES` y `VAT_RATES`.

## Desarrollo local

```bash
composer validate --no-check-publish
composer test
```

No ejecutar pruebas de emisión contra homologación o producción: una
autorización exitosa crea un comprobante fiscal real.
