<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Registry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\EntityRegistryDriverInterface;
use Closure;
use SimpleXMLElement;

/**
 * Official GUS BIR 1.1 (`gus_bir1`) SOAP 1.2 + WS-Addressing + MTOM/XOP adapter
 * with JSON REST gateway fallback when configured URL ends in `.json` or returns `application/json`.
 *
 * Uses strictly the `$apiUrl` and `$apiKey` configured in `{$prefix}mod_integrations_records`
 * (zero hardcoded external domains).
 *
 * @package App\Modules\Panel\Automation\Integrations\Infrastructure\Registry
 */
final readonly class GusBirRegistryDriver implements EntityRegistryDriverInterface
{
    public const string DRIVER_KEY = 'gus_bir1';

    private const string ACTION_LOGIN = 'http://CIS/BIR/PUBL/2014/07/IUslugaBIRzewnPubl/Zaloguj';
    private const string ACTION_SEARCH = 'http://CIS/BIR/PUBL/2014/07/IUslugaBIRzewnPubl/DaneSzukajPodmiotu';
    private const string NS_PUBL = 'http://CIS/BIR/PUBL/2014/07';
    private const string NS_DATA = 'http://CIS/BIR/PUBL/2014/07/DataContract';
    private const string SOAP_ENVELOPE_NS = 'http://www.w3.org/2003/05/soap-envelope';
    private const string WSA_NS = 'http://www.w3.org/2005/08/addressing';
    private const string MIME_JSON = 'application/json';

    public function getDriverKey(): string
    {
        return self::DRIVER_KEY;
    }

    /** {@inheritdoc} */
    public function lookup(
        string $identifier,
        string $apiUrl,
        ?string $apiKey,
        array $config,
        Closure $httpCaller,
    ): ?array {
        $digits = (string) preg_replace('/\D/', '', $identifier);
        if (!in_array(strlen($digits), [9, 10, 14], true) || trim($apiUrl) === '') {
            return null;
        }

        if ($this->shouldUseJsonGateway($apiUrl, $config)) {
            return $this->lookupViaJsonGateway($digits, $apiUrl, $apiKey, $httpCaller);
        }

        return $this->lookupViaSoapBir11($digits, $apiUrl, $apiKey, $config, $httpCaller);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function shouldUseJsonGateway(string $apiUrl, array $config): bool
    {
        $path = strtolower((string) parse_url($apiUrl, PHP_URL_PATH));

        return str_ends_with($path, '.json') || strtolower((string) ($config['protocol'] ?? '')) === 'json';
    }

    private function lookupViaJsonGateway(
        string $digits,
        string $apiUrl,
        ?string $apiKey,
        Closure $httpCaller,
    ): ?array {
        $headers = [
            'Content-Type' => self::MIME_JSON,
            'Accept'       => self::MIME_JSON,
        ];
        if ($apiKey !== null && $apiKey !== '') {
            $headers['X-API-Key'] = $apiKey;
        }
        $queryKey = strlen($digits) === 10 ? 'nip' : 'regon';
        $response = $httpCaller('POST', $apiUrl, $headers, (string) json_encode([$queryKey => $digits]));

        return $this->normalizeJsonEntity($response, $digits);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>|null
     */
    private function lookupViaSoapBir11(
        string $digits,
        string $apiUrl,
        ?string $apiKey,
        array $config,
        Closure $httpCaller,
    ): ?array {
        if ($apiKey === null || trim($apiKey) === '') {
            return null;
        }

        $loginXml = $this->buildSoapEnvelope(
            $apiUrl,
            self::ACTION_LOGIN,
            '<ns:Zaloguj><ns:pKluczUzytkownika>' . $this->escXml(trim($apiKey)) . '</ns:pKluczUzytkownika></ns:Zaloguj>'
        );
        $loginResp = $httpCaller('POST', $apiUrl, $this->buildSoapHeaders(self::ACTION_LOGIN), $loginXml);
        if ($this->isJsonResponse($loginResp)) {
            return $this->normalizeJsonEntity($loginResp, $digits);
        }

        $sid = $this->extractSoapTagText((string) ($loginResp['body'] ?? ''), 'ZalogujResult');

        return $sid !== '' ? $this->executeSoapSearch($digits, $apiUrl, $sid, $config, $httpCaller) : null;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>|null
     */
    private function executeSoapSearch(
        string $digits,
        string $apiUrl,
        string $sid,
        array $config,
        Closure $httpCaller,
    ): ?array {
        $paramTag = $this->resolveSearchParameterXml($digits, $config);
        $searchBody = '<ns:DaneSzukajPodmiotu xmlns:dat="' . self::NS_DATA . '">'
            . '<ns:pParametryWyszukiwania>' . $paramTag . '</ns:pParametryWyszukiwania>'
            . '</ns:DaneSzukajPodmiotu>';
        $searchXml = $this->buildSoapEnvelope($apiUrl, self::ACTION_SEARCH, $searchBody);
        $searchResp = $httpCaller('POST', $apiUrl, $this->buildSoapHeaders(self::ACTION_SEARCH, $sid), $searchXml);
        if ($this->isJsonResponse($searchResp)) {
            return $this->normalizeJsonEntity($searchResp, $digits);
        }

        $innerXml = $this->extractSoapTagText((string) ($searchResp['body'] ?? ''), 'DaneSzukajPodmiotuResult');

        return $innerXml !== '' ? $this->parseDaneXmlPayload($innerXml, $digits) : null;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function resolveSearchParameterXml(string $digits, array $config): string
    {
        if (strtolower((string) ($config['lookup_type'] ?? '')) === 'krs' && strlen($digits) === 10) {
            return '<dat:Krs>' . $this->escXml($digits) . '</dat:Krs>';
        }

        return strlen($digits) === 10
            ? '<dat:Nip>' . $this->escXml($digits) . '</dat:Nip>'
            : '<dat:Regon>' . $this->escXml($digits) . '</dat:Regon>';
    }

    /**
     * @return array<string, string>
     */
    private function buildSoapHeaders(string $action, ?string $sid = null): array
    {
        $headers = [
            'Content-Type' => 'application/soap+xml; charset=utf-8; action="' . $action . '"',
            'Accept'       => 'application/soap+xml, multipart/related, application/xop+xml, text/xml',
        ];
        if ($sid !== null && $sid !== '') {
            $headers['sid'] = $sid;
        }

        return $headers;
    }

    private function buildSoapEnvelope(string $toUrl, string $action, string $bodyInnerXml): string
    {
        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:soap="' . self::SOAP_ENVELOPE_NS . '" '
            . 'xmlns:ns="' . self::NS_PUBL . '" xmlns:wsa="' . self::WSA_NS . '">'
            . '<soap:Header>'
            . '<wsa:Action>' . $this->escXml($action) . '</wsa:Action>'
            . '<wsa:To>' . $this->escXml($toUrl) . '</wsa:To>'
            . '</soap:Header>'
            . '<soap:Body>' . $bodyInnerXml . '</soap:Body>'
            . '</soap:Envelope>';
    }

    /**
     * Strips MTOM/MIME multipart boundaries (`--uuid:...`) and extracts text of `$localTagName`.
     */
    public function stripMtomEnvelope(string $rawPayload): string
    {
        $trimmed = trim($rawPayload);
        if ($trimmed === '') {
            return '';
        }
        if (preg_match('/<(?:\w+:)?Envelope\b.*<\/(?:\w+:)?Envelope>/si', $trimmed, $m) === 1) {
            return $m[0];
        }

        return $trimmed;
    }

    private function extractSoapTagText(string $rawPayload, string $localTagName): string
    {
        $envelopeXml = $this->stripMtomEnvelope($rawPayload);
        $xml = $this->safeLoadXml($envelopeXml);
        if ($xml === null) {
            return '';
        }
        $pattern = '//' . '*[local-name()="' . $localTagName . '"]';
        $nodes = $xml->xpath($pattern);
        if (!is_array($nodes) || !isset($nodes[0])) {
            return '';
        }

        return trim((string) $nodes[0]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseDaneXmlPayload(string $innerXml, string $fallbackDigits): ?array
    {
        $xml = $this->safeLoadXml($innerXml);
        $errNodes = $xml?->xpath('//*[local-name()="ErrorCode"]');
        if ($xml === null || (is_array($errNodes) && isset($errNodes[0]) && trim((string) $errNodes[0]) !== '')) {
            return null;
        }
        $daneNodes = $xml->xpath('//*[local-name()="dane"]');
        $dane = (is_array($daneNodes) && isset($daneNodes[0])) ? $daneNodes[0] : null;
        $name = $dane !== null ? trim((string) ($dane->Nazwa ?? '')) : '';
        if ($dane === null || $name === '') {
            return null;
        }

        $bldg = trim((string) ($dane->NrNieruchomosci ?? ''));
        $apt = trim((string) ($dane->NrLokalu ?? ''));
        $houseNo = $apt !== '' ? ($bldg . '/' . $apt) : $bldg;
        $street = trim(trim((string) ($dane->Ulica ?? '')) . ' ' . $houseNo);
        $endDate = trim((string) ($dane->DataZakonczeniaDzialalnosci ?? ''));
        $nip = trim((string) ($dane->Nip ?? ''));
        $defaultNip = strlen($fallbackDigits) === 10 ? $fallbackDigits : '';

        return [
            'legal_name'     => $name,
            'tax_identifier' => $nip !== '' ? $nip : $defaultNip,
            'vat_status'     => $endDate !== '' ? 'inactive' : 'active',
            'street'         => $street,
            'postal_code'    => trim((string) ($dane->KodPocztowy ?? '')),
            'city'           => trim((string) ($dane->Miejscowosc ?? '')),
            'country_code'   => 'PL',
            'regon'          => trim((string) ($dane->Regon ?? '')),
            'krs'            => null,
            'bank_accounts'  => [],
        ];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function isJsonResponse(array $response): bool
    {
        $ct = strtolower((string) ($response['content_type'] ?? ''));

        return str_contains($ct, self::MIME_JSON)
            || (is_array($response['json'] ?? null) && $response['json'] !== []);
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>|null
     */
    private function normalizeJsonEntity(array $response, string $digits): ?array
    {
        $entity = $response['json']['data'] ?? $response['json'] ?? null;
        if (!is_array($entity) || empty($entity['name'] ?? $entity['Nazwa'] ?? '')) {
            return null;
        }
        $street = trim(((string) ($entity['street'] ?? $entity['Ulica'] ?? '')) . ' '
            . ((string) ($entity['building_no'] ?? $entity['NrNieruchomosci'] ?? '')));

        return [
            'legal_name'     => trim((string) ($entity['name'] ?? $entity['Nazwa'] ?? '')),
            'tax_identifier' => (string) ($entity['nip'] ?? $entity['Nip'] ?? $digits),
            'vat_status'     => 'active',
            'street'         => $street,
            'postal_code'    => (string) ($entity['postal_code'] ?? $entity['KodPocztowy'] ?? ''),
            'city'           => (string) ($entity['city'] ?? $entity['Miejscowosc'] ?? ''),
            'country_code'   => 'PL',
            'regon'          => (string) ($entity['regon'] ?? $entity['Regon'] ?? ''),
            'krs'            => isset($entity['krs']) ? (string) $entity['krs'] : null,
            'bank_accounts'  => [],
        ];
    }

    private function safeLoadXml(string $rawXml): ?SimpleXMLElement
    {
        if (trim($rawXml) === '') {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $parsed = simplexml_load_string($rawXml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $parsed instanceof SimpleXMLElement ? $parsed : null;
    }

    private function escXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
