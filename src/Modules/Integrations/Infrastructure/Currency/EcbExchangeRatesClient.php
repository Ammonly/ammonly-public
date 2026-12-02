<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Integrations\Infrastructure\Currency;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Modules\Integrations\Domain\Exception\ExchangeRatesException;
use App\Modules\Integrations\Domain\Exception\IntegrationNetworkException;
use App\Modules\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use Exception;
use PDO;
use SimpleXMLElement;

/**
 * European Central Bank (ECB) Daily Reference Exchange Rates XML client (`eurofxref-daily.xml`).
 *
 * Reads configuration strictly from the active tier's `{prefix}mod_integrations_records`
 * (`driver = 'ecb_rates'`, `status = 'active'`), fetches XML via `SsrfProtectionClient`,
 * parses without network entity loading (`LIBXML_NONET`), and normalizes rates to Ammonly's
 * canonical convention (`1 <CODE> = rate EUR`, with `EUR = 1.0`).
 */
final readonly class EcbExchangeRatesClient implements ExchangeRatesProviderInterface
{
    private const string DEFAULT_API_URL = '';

    public function __construct(
        private SsrfProtectionClientInterface $httpClient = new SsrfProtectionClient(),
        private string $apiUrl = self::DEFAULT_API_URL,
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null
    ) {
    }

    public function getDriver(): string
    {
        return 'ecb_rates';
    }

    /**
     * Fetches daily ECB reference exchange rates normalized to `EUR = 1.0` (`1 <CODE> = (1 / quote) EUR`).
     *
     * @return array{table: string, effective_date: string, rates: array<string, float>}
     * @throws ExchangeRatesException If integration is inactive or XML payload is invalid.
     */
    public function fetchExchangeRates(): array
    {
        $endpointUrl = $this->resolveEndpointUrl();
        if ($endpointUrl === '') {
            throw new ExchangeRatesException('ECB Exchange Rates integration is not configured or inactive.');
        }

        try {
            $response = $this->httpClient->get(
                $endpointUrl,
                ['Accept' => 'application/xml, text/xml', 'User-Agent' => 'Ammonly/1.0'],
                5
            );
        } catch (IntegrationNetworkException $e) {
            throw new ExchangeRatesException('Failed to connect to ECB Exchange Rates API: ' . $e->getMessage(), 0, $e);
        }

        if ($response['status'] !== 200) {
            throw new ExchangeRatesException(sprintf('ECB API returned HTTP status %d.', $response['status']));
        }

        return $this->parseXmlPayload($response['body']);
    }

    private const int MAX_XML_BYTES = 1_048_576;

    /**
     * @return array{table: string, effective_date: string, rates: array<string, float>}
     */
    private function parseXmlPayload(string $xmlBody): array
    {
        if (trim($xmlBody) === '' || strlen($xmlBody) > self::MAX_XML_BYTES) {
            throw new ExchangeRatesException('Invalid or oversized XML response from ECB API.');
        }
        if (stripos($xmlBody, '<!DOCTYPE') !== false || stripos($xmlBody, '<!ENTITY') !== false) {
            throw new ExchangeRatesException('Unsafe XML DTD/entity declarations rejected from ECB API.');
        }

        $prevErrors = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($xmlBody, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
        }

        if (!$xml instanceof SimpleXMLElement) {
            throw new ExchangeRatesException('Invalid XML structure returned by ECB API.');
        }

        [$effectiveDate, $rates] = $this->extractCubeRates($xml);
        if (count($rates) <= 1) {
            throw new ExchangeRatesException('ECB XML feed did not contain any valid currency quotes.');
        }
        $date = $effectiveDate !== '' ? $effectiveDate : date('Y-m-d');

        return [
            'table'          => 'ECB/' . $date,
            'effective_date' => $date,
            'rates'          => $rates,
        ];
    }

    /**
     * @return array{0: string, 1: array<string, float>}
     */
    private function extractCubeRates(SimpleXMLElement $xml): array
    {
        $effectiveDate = '';
        $rates = ['EUR' => 1.0];

        foreach ($xml->xpath('//*[local-name()="Cube"]') ?: [] as $cube) {
            if ($cube instanceof SimpleXMLElement) {
                $this->applyCubeElement($cube, $effectiveDate, $rates);
            }
        }

        return [$effectiveDate, $rates];
    }

    /**
     * @param array<string, float> $rates
     */
    private function applyCubeElement(SimpleXMLElement $cube, string &$effectiveDate, array &$rates): void
    {
        $attrs = $cube->attributes();
        $timeAttr = isset($attrs['time']) ? trim((string) $attrs['time']) : '';
        if ($effectiveDate === '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $timeAttr) === 1) {
            $effectiveDate = $timeAttr;
        }

        $code = isset($attrs['currency']) ? strtoupper(trim((string) $attrs['currency'])) : '';
        $ecbQuote = isset($attrs['rate']) ? (float) $attrs['rate'] : 0.0;
        if (preg_match('/^[A-Z]{3}$/', $code) === 1 && $ecbQuote > 0.0) {
            $rates[$code] = round(1.0 / $ecbQuote, 8);
        }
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
            error_log('[EcbExchangeRatesClient] Failed to load integration config: ' . $e->getMessage());
        }

        return '';
    }
}
