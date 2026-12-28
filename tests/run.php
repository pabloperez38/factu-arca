<?php

declare(strict_types=1);

require __DIR__.'/../src/Constants.php';
require __DIR__.'/../src/Exceptions/ArcaException.php';
require __DIR__.'/../src/Exceptions/ArcaConfigurationException.php';
require __DIR__.'/../src/Exceptions/ArcaTransportException.php';
require __DIR__.'/../src/Exceptions/ArcaSoapFaultException.php';
require __DIR__.'/../src/Services/SoapTransport.php';
require __DIR__.'/../src/Services/WsaaAuthenticator.php';
require __DIR__.'/../src/Services/PadronService.php';
require __DIR__.'/../src/ArcaClient.php';
require __DIR__.'/../src/ArcaClientFactory.php';

use Pabloperez38\Facturas\ArcaClient;
use Pabloperez38\Facturas\ArcaClientFactory;
use Pabloperez38\Facturas\Exceptions\ArcaConfigurationException;
use Pabloperez38\Facturas\Services\SoapTransport;
use Pabloperez38\Facturas\Services\WsaaAuthenticator;

$config = [
    'tax_id' => '20123456786',
    'certificate' => "-----BEGIN CERTIFICATE-----\nfake\n-----END CERTIFICATE-----",
    'private_key' => "-----BEGIN PRIVATE KEY-----\nfake\n-----END PRIVATE KEY-----",
    'environment' => 'test',
    'timeout' => 30,
];

$factory = new ArcaClientFactory;
foreach ([
    ['', [], 'El identificador vacío del tenant debe rechazarse.'],
    ['tenant-a', [], 'Las credenciales incompletas del tenant deben rechazarse.'],
] as [$tenantId, $credentials, $message]) {
    try {
        $factory->forTenant($tenantId, $credentials);
        throw new RuntimeException($message);
    } catch (ArcaConfigurationException) {
        // Expected validation before any Laravel config or network access.
    }
}

$tenantAConfig = [...$config, 'cache_prefix' => 'facturas:tenant:'.hash('sha256', 'tenant-a').':'];
$tenantBConfig = [...$config, 'cache_prefix' => 'facturas:tenant:'.hash('sha256', 'tenant-b').':'];
$tenantAClient = new ArcaClient($tenantAConfig, new WsaaAuthenticator($tenantAConfig));
$tenantBClient = new ArcaClient($tenantBConfig, new WsaaAuthenticator($tenantBConfig));
$reservationKey = new ReflectionMethod(ArcaClient::class, 'reservationKey');
$sequencePendingKey = new ReflectionMethod(ArcaClient::class, 'sequencePendingKey');
if ($reservationKey->invoke($tenantAClient, 'sale:1') === $reservationKey->invoke($tenantBClient, 'sale:1')
    || $sequencePendingKey->invoke($tenantAClient, 1, 11) === $sequencePendingKey->invoke($tenantBClient, 1, 11)) {
    throw new RuntimeException('Las reservas y secuencias de dos tenants deben quedar aisladas.');
}

$recoveryMatcher = new ReflectionMethod(ArcaClient::class, 'matchesRecoveredVoucher');
$preparedForRecovery = [
    'date' => '2026-12-26',
    'header' => [
        'concept' => 1,
        'documentType' => 80,
        'documentNumber' => '20123456789',
        'receiverVatConditionId' => 1,
    ],
    'currencyId' => 'PES',
    'exchangeRate' => '1',
    'amounts' => ['sentTotal' => 12100],
    'detail' => [
        'ImpNeto' => '100.00',
        'ImpIVA' => '21.00',
        'ImpOpEx' => '0.00',
        'ImpTotConc' => '0.00',
        'ImpTrib' => '0.00',
    ],
];
$recordForRecovery = ['salesPoint' => 3, 'voucherType' => 1, 'number' => 9];
$foundForRecovery = [
    'salesPoint' => 3, 'voucherType' => 1, 'number' => 9,
    'date' => '2026-12-26', 'concept' => 1,
    'documentType' => 80, 'documentNumber' => '20123456789',
    'receiverVatConditionId' => 1, 'currencyId' => 'PES',
    'exchangeRate' => '1', 'totalAmount' => 12100,
    'netAmount' => 10000, 'vatAmount' => 2100,
    'exemptAmount' => 0, 'untaxedAmount' => 0, 'taxAmount' => 0,
];
if (! $recoveryMatcher->invoke($client = new ArcaClient($config, new WsaaAuthenticator($config)), $foundForRecovery, $recordForRecovery, $preparedForRecovery)) {
    throw new RuntimeException('La recuperación debe aceptar un comprobante fiscal idéntico.');
}
$wrongReceiver = [...$foundForRecovery, 'documentNumber' => '20111111118'];
if ($recoveryMatcher->invoke($client, $wrongReceiver, $recordForRecovery, $preparedForRecovery)) {
    throw new RuntimeException('La recuperación no debe aceptar un CUIT receptor diferente.');
}
$wrongTotal = [...$foundForRecovery, 'totalAmount' => 12101];
if ($recoveryMatcher->invoke($client, $wrongTotal, $recordForRecovery, $preparedForRecovery)) {
    throw new RuntimeException('La recuperación no debe aceptar un importe total diferente.');
}

$client = new ArcaClient($config, new WsaaAuthenticator($config));

$missingIdempotencyRejected = false;
try {
    $client->issue([
        'issuer' => 'monotributo',
        'salesPoint' => 3,
        'to' => ['condition' => 'consumidor_final'],
        'items' => [['amount' => 150_000]],
    ]);
} catch (InvalidArgumentException $exception) {
    $missingIdempotencyRejected = str_contains($exception->getMessage(), 'idempotencyKey es obligatorio');
}
if (! $missingIdempotencyRejected) {
    throw new RuntimeException('La emisión debe exigir una clave de idempotencia.');
}

$cInvoice = $client->preview([
    'issuer' => 'monotributo',
    'salesPoint' => 3,
    'to' => ['condition' => 'consumidor_final'],
    'items' => [['amount' => 150_000]],
]);
if ($cInvoice['voucherType'] !== 11 || $cInvoice['request']['ImpTotal'] !== '1500.00') {
    throw new RuntimeException('Falló la previsualización clase C.');
}

$aInvoice = $client->preview([
    'issuer' => 'responsable_inscripto',
    'salesPoint' => 3,
    'to' => ['condition' => 'responsable_inscripto', 'cuit' => '20123456789'],
    'items' => [['net' => 10_000, 'vat' => 21]],
]);
if ($aInvoice['voucherType'] !== 1 || $aInvoice['request']['ImpIVA'] !== '21.00') {
    throw new RuntimeException('Falló la derivación de IVA clase A.');
}
if (($aInvoice['request']['Iva']['AlicIva'][0]['Id'] ?? null) !== 5) {
    throw new RuntimeException('Falló el mapeo de alícuota IVA.');
}

$adjustedInvoice = $client->preview([
    'issuer' => 'responsable_inscripto',
    'salesPoint' => 3,
    'to' => ['condition' => 'responsable_inscripto', 'cuit' => '20123456789'],
    'items' => [['net' => 10_000, 'vat' => 21]],
    'total' => 12_101,
]);
if ($adjustedInvoice['amounts']['vatAdjustment'] !== 1 || $adjustedInvoice['request']['ImpIVA'] !== '21.01') {
    throw new RuntimeException('Falló la conciliación de un centavo por alícuota.');
}

$dateRejected = false;
try {
    $client->preview([
        'issuer' => 'monotributo',
        'salesPoint' => 3,
        'to' => ['condition' => 'consumidor_final'],
        'date' => '2000-01-01',
        'items' => [['amount' => 100]],
    ]);
} catch (InvalidArgumentException) {
    $dateRejected = true;
}
if (! $dateRejected) {
    throw new RuntimeException('La validación de ventana de fechas no rechazó una fecha antigua.');
}

$qrUrl = $client->qrUrl([
    'salesPoint' => 3,
    'voucherType' => 6,
    'number' => 41,
    'date' => '2026-12-26',
    'total' => 150_000,
    'cae' => '12345678901234',
    'document' => ['type' => 99, 'number' => '0'],
]);
parse_str((string) parse_url($qrUrl, PHP_URL_QUERY), $query);
$payload = json_decode(base64_decode((string) ($query['p'] ?? ''), true) ?: '', true, flags: JSON_THROW_ON_ERROR);
if (($payload['tipoDocRec'] ?? null) !== 99 || ($payload['nroDocRec'] ?? null) !== 0) {
    throw new RuntimeException('El QR no incluye el documento del consumidor final.');
}

$soap = new SoapTransport($config);
$envelopeBuilder = new ReflectionMethod($soap, 'buildEnvelope');
$envelope = $envelopeBuilder->invoke($soap, 'wsfe', '1.2', 'FECAESolicitar', 'http://ar.gov.afip.dif.FEV1/', [
    'Auth' => ['Token' => 't', 'Sign' => 's', 'Cuit' => 20123456786],
]);
$xml = new DOMDocument;
if (! $xml->loadXML($envelope) || ! str_contains($envelope, 'FECAESolicitar')) {
    throw new RuntimeException('Falló la creación del envelope SOAP.');
}

$padronEnvelope = $envelopeBuilder->invoke(
    $soap,
    'padron-a5',
    '1.1',
    'getPersona_v2',
    'http://a5.soap.ws.server.puc.sr/',
    [
        'token' => 't',
        'sign' => 's',
        'cuitRepresentada' => 20123456786,
        'idPersona' => 20275293556,
    ],
);
$padronXml = new DOMDocument;
if (! $padronXml->loadXML($padronEnvelope)) {
    throw new RuntimeException('Falló la creación del envelope SOAP de Padrón.');
}
$padronXpath = new DOMXPath($padronXml);
$padronOperation = $padronXpath->query('//*[local-name()="getPersona_v2"]')->item(0);
if (! $padronOperation instanceof DOMElement
    || $padronOperation->namespaceURI !== 'http://a5.soap.ws.server.puc.sr/') {
    throw new RuntimeException('La operación de Padrón debe conservar su namespace.');
}
foreach (['token', 'sign', 'cuitRepresentada', 'idPersona'] as $parameter) {
    $parameterNode = $padronXpath->query('//*[local-name()="'.$parameter.'"]')->item(0);
    if (! $parameterNode instanceof DOMElement || $parameterNode->namespaceURI !== null) {
        throw new RuntimeException("El parámetro SOAP {$parameter} debe quedar sin namespace.");
    }
}

$ticketBuilder = new ReflectionMethod(WsaaAuthenticator::class, 'loginTicket');
$ticketXml = new DOMDocument;
if (! $ticketXml->loadXML($ticketBuilder->invoke(new WsaaAuthenticator($config), 'ws_sr_constancia_inscripcion'))) {
    throw new RuntimeException('Falló la creación del TRA de WSAA.');
}
$ticketXpath = new DOMXPath($ticketXml);
$uniqueId = $ticketXpath->query('//*[local-name()="uniqueId"]')->item(0)?->textContent;
if (! is_string($uniqueId) || ! ctype_digit($uniqueId) || (int) $uniqueId > 4_294_967_295) {
    throw new RuntimeException('El uniqueId del TRA debe caber en un unsignedInt de 32 bits.');
}
foreach (['generationTime', 'expirationTime'] as $timestamp) {
    $value = $ticketXpath->query('//*[local-name()="'.$timestamp.'"]')->item(0)?->textContent;
    if (! is_string($value) || ! str_ends_with($value, '-03:00')) {
        throw new RuntimeException("El campo {$timestamp} del TRA debe usar el offset -03:00.");
    }
}

$privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$csr = openssl_csr_new(['commonName' => 'test'], $privateKey, ['digest_alg' => 'sha256']);
$certificate = openssl_csr_sign($csr, null, $privateKey, 1, ['digest_alg' => 'sha256']);
if (! $privateKey || ! $csr || ! $certificate
    || ! openssl_pkey_export($privateKey, $privateKeyPem)
    || ! openssl_x509_export($certificate, $certificatePem)) {
    throw new RuntimeException('No se pudo preparar el certificado efímero de prueba.');
}
$signer = new ReflectionMethod(WsaaAuthenticator::class, 'signTicket');
$cms = $signer->invoke(new WsaaAuthenticator($config), '<loginTicketRequest/>', $certificatePem, $privateKeyPem);
$signedPath = tempnam(sys_get_temp_dir(), 'facturas-cms-test-');
$signerCertificatePath = tempnam(sys_get_temp_dir(), 'facturas-cms-certificate-');
if ($signedPath === false || $signerCertificatePath === false) {
    throw new RuntimeException('No se pudieron crear temporales para verificar CMS.');
}
try {
    $signedDer = base64_decode($cms, true);
    if ($signedDer === false || file_put_contents($signedPath, $signedDer) === false
        || file_put_contents($signerCertificatePath, $certificatePem) === false
        || ! openssl_cms_verify(
            $signedPath,
            OPENSSL_CMS_BINARY | OPENSSL_CMS_NOVERIFY,
            $signerCertificatePath,
            [],
            null,
            null,
            null,
            null,
            OPENSSL_ENCODING_DER,
        )) {
        throw new RuntimeException('La firma CMS generada no se pudo verificar.');
    }
} finally {
    @unlink($signedPath);
    @unlink($signerCertificatePath);
}

echo "OK: preview, importes, fechas, QR, SOAP y CMS WSAA\n";
