<?php

declare(strict_types=1);

namespace LaPyme\Facturas\Services;

use Illuminate\Support\Facades\Http;
use LaPyme\Facturas\Exceptions\ArcaConfigurationException;
use LaPyme\Facturas\Exceptions\ArcaSoapFaultException;
use LaPyme\Facturas\Exceptions\ArcaTransportException;

final class SoapTransport
{
    private const SERVICES = [
        'wsaa' => [
            'namespace' => 'http://wsaa.view.sua.dvadac.desein.afip.gov',
            'soap_version' => '1.1',
            'test' => 'https://wsaahomo.afip.gov.ar/ws/services/LoginCms',
            'production' => 'https://wsaa.afip.gov.ar/ws/services/LoginCms',
        ],
        'wsfe' => [
            'namespace' => 'http://ar.gov.afip.dif.FEV1/',
            'soap_version' => '1.2',
            'test' => 'https://wswhomo.afip.gov.ar/wsfev1/service.asmx',
            'production' => 'https://servicios1.afip.gov.ar/wsfev1/service.asmx',
        ],
        'padron-a5' => [
            'namespace' => 'http://a5.soap.ws.server.puc.sr/',
            'soap_version' => '1.1',
            'test' => 'https://awshomo.afip.gov.ar/sr-padron/webservices/personaServiceA5',
            'production' => 'https://aws.afip.gov.ar/sr-padron/webservices/personaServiceA5',
        ],
        'padron-a13' => [
            'namespace' => 'http://a13.soap.ws.server.puc.sr/',
            'soap_version' => '1.1',
            'test' => 'https://awshomo.afip.gov.ar/sr-padron/webservices/personaServiceA13',
            'production' => 'https://aws.afip.gov.ar/sr-padron/webservices/personaServiceA13',
        ],
    ];

    public function __construct(private readonly array $config) {}

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|string|null
     */
    public function execute(string $service, string $operation, array $body): array|string|null
    {
        $serviceConfig = self::SERVICES[$service] ?? null;
        if ($serviceConfig === null) {
            throw new ArcaConfigurationException("Servicio ARCA no soportado: {$service}");
        }

        $endpoint = $serviceConfig[$this->config['environment']] ?? null;
        if (! is_string($endpoint)) {
            throw new ArcaConfigurationException('ARCA_ENVIRONMENT debe ser test o production.');
        }

        $namespace = $serviceConfig['namespace'];
        $soapVersion = $serviceConfig['soap_version'];
        $xml = $this->buildEnvelope($service, $soapVersion, $operation, $namespace, $body);

        $action = $namespace . $operation;
        $headers = $soapVersion === '1.2'
            ? ['Content-Type' => 'application/soap+xml; charset=utf-8; action="' . $action . '"']
            : ['Content-Type' => 'text/xml; charset=utf-8'];
        if ($soapVersion === '1.1') {
            $headers['SOAPAction'] = in_array($service, ['wsaa', 'padron-a5', 'padron-a13'], true)
                ? '""'
                : '"' . $action . '"';
        }


        try {
            $response = Http::withHeaders($headers)
                ->timeout((int) ($this->config['timeout'] ?? 30))
                ->withBody($xml, $headers['Content-Type'])
                ->post($endpoint);
        } catch (\Throwable $exception) {
            throw new ArcaTransportException(
                sprintf(
                    'Falló la conexión con ARCA (%s:%s). Error original: %s. Archivo: %s:%d',
                    $service,
                    $operation,
                    $exception->getMessage(),
                    $exception->getFile(),
                    $exception->getLine()
                ),
                previous: $exception,
            );
        }

        $responseXml = $response->body();
        if ($responseXml === '' || ! str_contains($responseXml, '<')) {
            throw new ArcaTransportException(
                "ARCA devolvió una respuesta HTTP no SOAP en {$service}:{$operation} (HTTP {$response->status()}).",
            );
        }

        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $hasDoctype = stripos($responseXml, '<!DOCTYPE') !== false;
            $isValidXml = ! $hasDoctype && $document->loadXML($responseXml, LIBXML_NONET | LIBXML_NOBLANKS);
            if (! $isValidXml) {
                $contentType = trim((string) $response->header('Content-Type'));
                $contentType = $contentType !== '' ? $contentType : 'no informado';
                $parseError = libxml_get_errors()[0] ?? null;
                $reason = $hasDoctype
                    ? 'La respuesta contiene un DOCTYPE no permitido.'
                    : ($parseError instanceof \LibXMLError
                        ? sprintf(
                            'Error XML: %s (línea %d, columna %d).',
                            trim($parseError->message),
                            $parseError->line,
                            $parseError->column,
                        )
                        : 'Libxml no pudo interpretar la respuesta.');

                throw new ArcaTransportException(
                    "La respuesta SOAP de {$service}:{$operation} no es XML válido"
                        . " (HTTP {$response->status()}, Content-Type: {$contentType}). {$reason}",
                );
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($service === 'padron-a5') {
            file_put_contents(
                storage_path('logs/arca-padron-response.html'),
                $responseXml
            );
        }

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('soap11', 'http://schemas.xmlsoap.org/soap/envelope/');
        $xpath->registerNamespace('soap12', 'http://www.w3.org/2003/05/soap-envelope');
        $fault = $xpath->query('/*[local-name()="Envelope"]/*[local-name()="Body"]/*[local-name()="Fault"]')?->item(0);
        if ($fault instanceof \DOMElement) {
            $faultCode = $xpath->query('.//*[local-name()="faultcode" or local-name()="Value"]', $fault)?->item(0)?->textContent;
            $faultMessage = $xpath->query('.//*[local-name()="faultstring" or local-name()="Text"]', $fault)?->item(0)?->textContent;
            throw new ArcaSoapFaultException(
                trim($faultMessage ?: 'ARCA devolvió un SOAP fault.'),
                $faultCode ? trim($faultCode) : null,
            );
        }

        $bodyNode = $xpath->query('/*[local-name()="Envelope"]/*[local-name()="Body"]/*[1]')?->item(0);
        if (! $bodyNode instanceof \DOMElement) {
            throw new ArcaTransportException("La respuesta SOAP de {$service}:{$operation} no contiene Body.");
        }

        return $this->elementToValue($bodyNode);
    }

    private function buildEnvelope(
        string $service,
        string $soapVersion,
        string $operation,
        string $namespace,
        array $body
    ): string {
        $soapNamespace = $soapVersion === '1.2'
            ? 'http://www.w3.org/2003/05/soap-envelope'
            : 'http://schemas.xmlsoap.org/soap/envelope/';

        $document = new \DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = false;
        $envelope = $document->createElementNS($soapNamespace, 'soap:Envelope');
        $document->appendChild($envelope);
        $bodyElement = $document->createElementNS($soapNamespace, 'soap:Body');
        $envelope->appendChild($bodyElement);
        $operationName = in_array($service, ['padron-a5', 'padron-a13'], true)
            ? 'arca:' . $operation
            : $operation;
        $operationElement = $document->createElementNS($namespace, $operationName);
        $bodyElement->appendChild($operationElement);
        foreach ($body as $name => $value) {
            $this->appendValue($document, $operationElement, (string) $name, $value, $namespace);
        }

        return $document->saveXML() ?: '';
    }

    private function appendValue(
        \DOMDocument $document,
        \DOMElement $parent,
        string $name,
        mixed $value,
        string $namespace
    ): void {
        if ($value === null) {
            return;
        }

        if (is_array($value) && array_is_list($value)) {
            foreach ($value as $item) {
                $this->appendValue($document, $parent, $name, $item, $namespace);
            }

            return;
        }

        // Los parámetros del método SOAP deben ir sin namespace.
        $element = $document->createElement($name);
        $parent->appendChild($element);

        if (is_array($value)) {
            foreach ($value as $childName => $childValue) {
                $this->appendValue(
                    $document,
                    $element,
                    (string) $childName,
                    $childValue,
                    $namespace
                );
            }

            return;
        }

        $element->appendChild(
            $document->createTextNode(
                is_bool($value) ? ($value ? 'true' : 'false') : (string) $value
            )
        );
    }

    private function elementToValue(\DOMElement $element): array|string|null
    {
        $value = [];
        foreach ($element->childNodes as $child) {
            if (! $child instanceof \DOMElement) {
                continue;
            }

            $key = $child->localName;
            $childValue = $this->elementToValue($child);
            if (array_key_exists($key, $value)) {
                if (! is_array($value[$key]) || ! array_is_list($value[$key])) {
                    $value[$key] = [$value[$key]];
                }
                $value[$key][] = $childValue;
            } else {
                $value[$key] = $childValue;
            }
        }

        return $value === [] ? trim($element->textContent) : $value;
    }
}
