<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Tax;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\EuVatRatesProviderInterface;
use App\Modules\Panel\Automation\Integrations\Domain\Exception\ExchangeRatesException;
use App\Modules\Panel\Automation\Integrations\Domain\Exception\IntegrationNetworkException;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxRateClass;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;
use SimpleXMLElement;

/**
 * European Commission TEDB ("Taxes in Europe Database" - `VatRetrievalService`) SOAP/XML client.
 *
 * Reads configuration strictly from `{prefix}mod_integrations_records` (`driver = 'eu_tedb_vat'`,
 * `status = 'active'`), dispatches requests via `SsrfProtectionClient` IP-pinning (zero `ext-soap`),
 * blocks XXE (`LIBXML_NONET`), skips territorial enclave overrides (`REGION`), and maps rates into
 * canonical `TaxRateClass` tiers.
 */
final readonly class EcTedbVatRatesClient implements EuVatRatesProviderInterface
{
    public const string DRIVER_KEY = 'eu_tedb_vat';
    private const string DEFAULT_API_URL = '';
    private const int MAX_XML_BYTES = 2_097_152;

    public function __construct(
        private SsrfProtectionClientInterface $httpClient = new SsrfProtectionClient(),
        private string $apiUrl = self::DEFAULT_API_URL,
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null,
        private ?string $projectRoot = null,
    ) {
    }

    public function getDriver(): string
    {
        return self::DRIVER_KEY;
    }

    public function hasActiveIntegration(): bool
    {
        return $this->resolveEndpointUrl() !== '';
    }

    public function fetchEuVatRates(?string $situationOn = null, array $memberStates = []): array
    {
        $endpointUrl = $this->resolveEndpointUrl();
        if ($endpointUrl === '') {
            throw new ExchangeRatesException('European Commission TEDB VAT integration is not configured or inactive.');
        }

        $dateStr = $this->normalizeSituationDate($situationOn);
        $schema = $this->loadSchemaConfig();
        $states = $this->normalizeMemberStates($memberStates, $schema['eu_member_states']);
        $envelopeXml = $this->buildRetrieveVatRatesEnvelope($schema, $states, $dateStr);

        try {
            $response = $this->httpClient->post(
                $endpointUrl,
                [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'Accept'       => 'text/xml, application/xml',
                    'SOAPAction'   => '""',
                    'User-Agent'   => 'Ammonly/1.0',
                ],
                $envelopeXml,
                10
            );
        } catch (IntegrationNetworkException | InvalidArgumentException $e) {
            throw new ExchangeRatesException('Failed to connect to EC TEDB VAT API: ' . $e->getMessage(), 0, $e);
        }

        if ($response['status'] !== 200) {
            throw new ExchangeRatesException(sprintf('EC TEDB VAT API returned HTTP status %d.', $response['status']));
        }

        return [
            'situation_on'     => $dateStr,
            'source'           => 'EC_TEDB',
            'rates_by_country' => $this->parseSoapResponse($response['body']),
        ];
    }

    private function normalizeSituationDate(?string $situationOn): string
    {
        $trimmed = trim((string) ($situationOn ?? ''));
        if ($trimmed === '') {
            return (new DateTimeImmutable())->format('Y-m-d');
        }
        try {
            return (new DateTimeImmutable($trimmed))->format('Y-m-d');
        } catch (Exception $e) {
            throw new ExchangeRatesException(sprintf('Invalid TEDB situationOn date "%s".', $trimmed), 0, $e);
        }
    }

    /**
     * @param list<string> $requested
     * @param list<string> $defaultStates
     * @return list<string>
     */
    private function normalizeMemberStates(array $requested, array $defaultStates): array
    {
        $clean = [];
        foreach (($requested !== [] ? $requested : $defaultStates) as $raw) {
            $cc = strtoupper(trim((string) $raw));
            $cc = $cc === 'GR' ? 'EL' : $cc;
            if (preg_match('/^[A-Z]{2}$/', $cc) === 1) {
                $clean[$cc] = $cc;
            }
        }
        if ($clean === []) {
            throw new ExchangeRatesException('At least one valid ISO member-state code is required for TEDB lookup.');
        }

        return array_values($clean);
    }

    /**
     * @param array{soap_envelope_ns: string, service_ns: string, types_ns: string, eu_member_states: list<string>} $cfg
     * @param list<string> $states
     */
    private function buildRetrieveVatRatesEnvelope(array $cfg, array $states, string $dateStr): string
    {
        $soapNs = htmlspecialchars($cfg['soap_envelope_ns'], ENT_XML1);
        $svcNs = htmlspecialchars($cfg['service_ns'], ENT_XML1);
        $typNs = htmlspecialchars($cfg['types_ns'], ENT_XML1);
        $isoNodes = implode('', array_map(
            static fn(string $cc): string => '<urn1:isoCode>' . htmlspecialchars($cc, ENT_XML1) . '</urn1:isoCode>',
            $states
        ));

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<soapenv:Envelope xmlns:soapenv="' . $soapNs . '" '
            . 'xmlns:urn="' . $svcNs . '" xmlns:urn1="' . $typNs . '">'
            . '<soapenv:Header/><soapenv:Body><urn:retrieveVatRatesReqMsg>'
            . '<urn1:memberStates>' . $isoNodes . '</urn1:memberStates>'
            . '<urn1:situationOn>' . htmlspecialchars($dateStr, ENT_XML1) . '</urn1:situationOn>'
            . '</urn:retrieveVatRatesReqMsg></soapenv:Body></soapenv:Envelope>';
    }

    /** @return array<string, array<string, float>> */
    private function parseSoapResponse(string $xmlBody): array
    {
        if (trim($xmlBody) === '' || strlen($xmlBody) > self::MAX_XML_BYTES) {
            throw new ExchangeRatesException('Invalid or oversized SOAP XML response from EC TEDB VAT API.');
        }
        if (stripos($xmlBody, '<!DOCTYPE') !== false || stripos($xmlBody, '<!ENTITY') !== false) {
            throw new ExchangeRatesException('Unsafe XML DTD/entity declarations rejected from EC TEDB VAT API.');
        }

        $prevErrors = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($xmlBody, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
        }
        if (!$xml instanceof SimpleXMLElement) {
            throw new ExchangeRatesException('Malformed XML returned by EC TEDB VAT API.');
        }

        $faults = $xml->xpath('//*[local-name()="Fault"]');
        if (is_array($faults) && $faults !== []) {
            $faultStr = trim((string) (($xml->xpath('//*[local-name()="faultstring"]')[0] ?? null) ?? 'SOAP Fault'));
            throw new ExchangeRatesException('EC TEDB SOAP Fault: ' . $faultStr);
        }

        $resolved = $this->finalizeCountryMatrix($this->collectCountryRateCandidates($xml));
        if ($resolved === []) {
            throw new ExchangeRatesException('EC TEDB response did not contain any valid member-state VAT rates.');
        }

        return $resolved;
    }

    /** @return array<string, array<string, list<float>>> */
    private function collectCountryRateCandidates(SimpleXMLElement $xml): array
    {
        $buckets = [];
        foreach ($xml->xpath('//*[local-name()="vatRateResults" or local-name()="vatRatesResult"]') ?: [] as $node) {
            if (!$node instanceof SimpleXMLElement || $this->isRegionalEnclaveEntry($node)) {
                continue;
            }
            $cc = strtoupper(trim($this->firstChildText($node, 'memberState')));
            if (preg_match('/^[A-Z]{2}$/', $cc) !== 1) {
                continue;
            }
            $buckets[$cc] ??= [
                'standard_general' => [], 'standard_any' => [],
                'reduced' => [], 'super_reduced' => [], 'parking' => [],
            ];
            $hasCategory = ($node->xpath('./*[local-name()="category"]') ?: []) !== [];
            $topType = strtoupper(trim($this->firstChildText($node, 'type')));
            foreach ($node->xpath('./*[local-name()="rate" or local-name()="rates"]') ?: [] as $rateNode) {
                if ($rateNode instanceof SimpleXMLElement) {
                    $this->absorbRateNode($buckets[$cc], $rateNode, $topType, $hasCategory);
                }
            }
        }

        return $buckets;
    }

    /** @param array<string, list<float>> $countryBucket */
    private function absorbRateNode(
        array &$countryBucket,
        SimpleXMLElement $rateNode,
        string $topType,
        bool $hasCategory,
    ): void {
        $rawVal = $this->firstChildText($rateNode, 'value') ?: $this->firstChildText($rateNode, 'rateValue');
        if (!is_numeric($rawVal) || (float) $rawVal <= 0.0) {
            return;
        }
        $val = round((float) $rawVal, 2);
        $subType = strtoupper(trim(
            $this->firstChildText($rateNode, 'type') ?: $this->firstChildText($rateNode, 'rateType')
        ));

        if ($topType === 'STANDARD' || str_contains($subType, 'STANDARD')) {
            if (!$hasCategory) {
                $countryBucket['standard_general'][] = $val;
            }
            $countryBucket['standard_any'][] = $val;
        } elseif (str_contains($subType, 'PARKING')) {
            $countryBucket['parking'][] = $val;
        } elseif (str_contains($subType, 'SUPER_REDUCED')) {
            $countryBucket['super_reduced'][] = $val;
        } elseif ($topType === 'REDUCED' || str_contains($subType, 'REDUCED') || $subType === 'DEFAULT') {
            $countryBucket['reduced'][] = $val;
        }
    }

    /**
     * @param array<string, array<string, list<float>>> $buckets
     * @return array<string, array<string, float>>
     */
    private function finalizeCountryMatrix(array $buckets): array
    {
        $matrix = [];
        foreach ($buckets as $cc => $b) {
            $entry = self::buildCountryEntryFromBucket($b);
            if ($entry === []) {
                continue;
            }
            $matrix[$cc] = $entry;
            if ($cc === 'EL' && !isset($matrix['GR'])) {
                $matrix['GR'] = $entry;
            }
        }

        return $matrix;
    }

    /**
     * @param array<string, list<float>> $b
     * @return array<string, float>
     */
    private static function buildCountryEntryFromBucket(array $b): array
    {
        $entry = [];
        $std = $b['standard_general'] !== [] ? $b['standard_general'] : $b['standard_any'];
        if ($std !== []) {
            $entry[TaxRateClass::STANDARD->value] = max($std);
        }
        $reduced = self::uniqueSortedDescending($b['reduced']);
        if (isset($reduced[0])) {
            $entry[TaxRateClass::REDUCED->value] = $reduced[0];
        }
        $super = self::uniqueSortedDescending($b['super_reduced']);
        if (isset($super[0])) {
            $entry[TaxRateClass::SUPER_REDUCED->value] = end($super);
        } elseif (isset($reduced[1])) {
            $entry[TaxRateClass::SUPER_REDUCED->value] = $reduced[1];
        }
        $parking = self::uniqueSortedDescending($b['parking']);
        if (isset($parking[0])) {
            $entry[TaxRateClass::PARKING->value] = $parking[0];
        }

        return $entry;
    }

    private function isRegionalEnclaveEntry(SimpleXMLElement $node): bool
    {
        foreach ($node->xpath('./*[local-name()="category"]/*[local-name()="identifier"]') ?: [] as $idNode) {
            $ident = strtoupper(trim((string) $idNode));
            if ($ident === 'REGION' || str_starts_with($ident, 'REGION_')) {
                return true;
            }
        }

        return false;
    }

    private function firstChildText(SimpleXMLElement $parent, string $localName): string
    {
        $found = $parent->xpath('./*[local-name()="' . $localName . '"]');

        return is_array($found) && isset($found[0]) ? trim((string) $found[0]) : '';
    }

    /** @param list<float> $values @return list<float> */
    private static function uniqueSortedDescending(array $values): array
    {
        $map = [];
        foreach ($values as $v) {
            $map[sprintf('%.2f', $v)] = round($v, 2);
        }
        $unique = array_values($map);
        rsort($unique, SORT_NUMERIC);

        return $unique;
    }

    /** @return array{soap_envelope_ns: string, service_ns: string, types_ns: string, eu_member_states: list<string>} */
    private function loadSchemaConfig(): array
    {
        $root = $this->projectRoot !== null && $this->projectRoot !== ''
            ? rtrim($this->projectRoot, '/\\')
            : dirname(__DIR__, 7);
        $path = $root . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR
            . 'schemas' . DIRECTORY_SEPARATOR . 'tax' . DIRECTORY_SEPARATOR . 'tedb_vat_schema.json';
        if (!is_file($path)) {
            throw new ExchangeRatesException('Missing TEDB VAT schema configuration file.');
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new ExchangeRatesException('Invalid TEDB VAT schema configuration JSON.');
        }
        /** @var list<string> $states */
        $states = is_array($decoded['eu_member_states'] ?? null) ? $decoded['eu_member_states'] : [];

        return [
            'soap_envelope_ns' => (string) ($decoded['soap_envelope_ns'] ?? ''),
            'service_ns'       => (string) ($decoded['service_ns'] ?? ''),
            'types_ns'         => (string) ($decoded['types_ns'] ?? ''),
            'eu_member_states' => $states,
        ];
    }

    private function resolveEndpointUrl(): string
    {
        $direct = trim($this->apiUrl);
        if ($direct !== '' || $this->pdo === null) {
            return $direct;
        }
        try {
            $prefix = SqlIdentifierValidator::assertIdentifier(
                $this->tablePrefix ?? (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix()
            );
            $tbl = SqlIdentifierValidator::quote($prefix . 'mod_integrations_records');
            $stmt = $this->pdo->prepare(
                "SELECT `status`, `api_url` FROM {$tbl} "
                . 'WHERE `driver` = :driver AND `special_access` = 1 LIMIT 1'
            );
            $stmt->execute([':driver' => $this->getDriver()]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && ($row['status'] ?? 'inactive') === 'active' && !empty($row['api_url'])) {
                return trim((string) $row['api_url']);
            }
        } catch (Exception $e) {
            error_log('[EcTedbVatRatesClient] Failed to load integration config: ' . $e->getMessage());
        }

        return '';
    }
}
