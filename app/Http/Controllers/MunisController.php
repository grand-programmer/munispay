<?php

namespace App\Http\Controllers;

use App\Services\MunisBilling;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;
use Throwable;

final class MunisController extends Controller
{
    private const SOAP_NAMESPACE = 'http://schemas.xmlsoap.org/soap/envelope/';

    public function wsdl(): Response
    {
        $wsdl = $this->contract();
        $address = $wsdl->getElementsByTagNameNS('http://schemas.xmlsoap.org/wsdl/soap/', 'address')->item(0);
        $address->setAttribute('location', config('munis.endpoint'));

        return $this->xmlResponse($wsdl);
    }

    public function handle(Request $request, MunisBilling $billing): Response
    {
        if ($request->server('MUNIS_CLIENT_VERIFIED') !== '1') {
            return $this->fault('Client', 'Munis client authentication required.', 403);
        }

        try {
            $operation = $this->operation($request->getContent());
            if ($operation === null) {
                return $this->fault('Client', 'Invalid Munis SOAP 1.1 request.');
            }
            if ($operation->localName === 'receivePayment' && $request->server('MUNIS_SIGNATURE_VERIFIED') !== '1') {
                return $this->fault('Client', 'Munis payment signature verification required.', 403);
            }

            $input = simplexml_import_dom($operation)->children(MunisBilling::XML_NAMESPACE);
            $result = match ($operation->localName) {
                'getSubject' => $billing->getSubject($input),
                'receivePayment' => $billing->receivePayment($input),
            };

            [$response, $body] = $this->envelope();
            $wrapper = $body->appendChild($response->createElementNS(
                MunisBilling::XML_NAMESPACE,
                'munis:'.$operation->localName.'Response',
            ));
            $this->appendFields($wrapper, $result);

            return $this->xmlResponse($response);
        } catch (Throwable $exception) {
            // Exception messages from the database can contain payment or applicant data.
            logger()->error('Munis SOAP request processing failed.', ['type' => $exception::class]);

            return $this->fault('Server', 'Munis request processing failed.');
        }
    }

    private function operation(string $xml): ?DOMElement
    {
        if ($xml === '' || strlen($xml) > 131_072) {
            return null;
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $document->loadXML($xml, LIBXML_NONET) || $document->doctype !== null) {
                return null;
            }
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('soap', self::SOAP_NAMESPACE);
            $bodies = $xpath->query('/soap:Envelope/soap:Body');
            $operations = $xpath->query('/soap:Envelope/soap:Body/*');
            if ($bodies->length !== 1 || $operations->length !== 1) {
                return null;
            }

            $header = $bodies->item(0)->previousElementSibling;
            if ($bodies->item(0)->nextElementSibling !== null || ($header !== null
                && ($header->previousElementSibling !== null || $header->namespaceURI !== self::SOAP_NAMESPACE || $header->localName !== 'Header'))) {
                return null;
            }

            $operation = $operations->item(0);
            if ($operation->namespaceURI !== MunisBilling::XML_NAMESPACE
                || ! in_array($operation->localName, ['getSubject', 'receivePayment'], true)) {
                return null;
            }

            $schema = new DOMDocument;
            $schemaElement = $this->contract()->getElementsByTagNameNS('http://www.w3.org/2001/XMLSchema', 'schema')->item(0);
            $schema->appendChild($schema->importNode($schemaElement, true));
            $input = new DOMDocument;
            $input->appendChild($input->importNode($operation, true));

            return $input->schemaValidateSource($schema->saveXML()) ? $input->documentElement : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function contract(): DOMDocument
    {
        $wsdl = new DOMDocument;
        if (! $wsdl->load(resource_path('wsdl/munis.wsdl'), LIBXML_NONET)) {
            throw new RuntimeException('Munis WSDL could not be loaded.');
        }

        return $wsdl;
    }

    private function envelope(): array
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $envelope = $document->appendChild($document->createElementNS(self::SOAP_NAMESPACE, 'soap:Envelope'));
        $body = $envelope->appendChild($document->createElementNS(self::SOAP_NAMESPACE, 'soap:Body'));

        return [$document, $body];
    }

    private function appendFields(DOMElement $parent, array $fields): void
    {
        $document = $parent->ownerDocument;
        foreach ($fields as $name => $value) {
            $items = is_array($value) && array_is_list($value) ? $value : [$value];
            foreach ($items as $item) {
                $child = $parent->appendChild($document->createElementNS(MunisBilling::XML_NAMESPACE, 'munis:'.$name));
                if (is_array($item)) {
                    $this->appendFields($child, $item);
                } else {
                    $child->appendChild($document->createTextNode((string) $item));
                }
            }
        }
    }

    private function fault(string $code, string $message, int $status = 500): Response
    {
        [$document, $body] = $this->envelope();
        $fault = $body->appendChild($document->createElementNS(self::SOAP_NAMESPACE, 'soap:Fault'));
        $fault->appendChild($document->createElement('faultcode', 'soap:'.$code));
        $fault->appendChild($document->createElement('faultstring', $message));

        return $this->xmlResponse($document, $status);
    }

    private function xmlResponse(DOMDocument $document, int $status = 200): Response
    {
        return response($document->saveXML(), $status, [
            'Content-Type' => 'text/xml; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
