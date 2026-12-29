<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Currency;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Modules\Panel\Automation\Integrations\Domain\Exception\ExchangeRatesException;
use App\Modules\Panel\Automation\Integrations\Domain\Exception\IntegrationNetworkException;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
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

    private const int MAX_LOOKBACK_DAYS = 7;

    /**
     * Fetches daily or dated ECB reference exchange rates normalized to `EUR = 1.0` (`1 <CODE> = (1 / quote) EUR`).
     *
     * @return array{
     *     table: string,
     *     effective_date: string,
     *     rates: array<string, float>,
     *     rates_decimal: array<string, string>
     * }
     * @throws ExchangeRatesException If integration is inactive, XML payload is invalid, or no cube precedes date.
     */
    public function fetchExchangeRates(?string $beforeDate = null): array
    {
        $endpointUrl = $this->resolveEndpointUrl();
        if ($endpointUrl === '') {
            throw new ExchangeRatesException('ECB Exchange Rates integration is not configured or inactive.');
        }

        $trimmedDate = $beforeDate !== null ? trim($beforeDate) : '';
        $anchor = null;
        if ($trimmedDate !== '') {
            try {
                $anchor = new DateTimeImmutable($trimmedDate);
            } catch (Exception $e) {
                throw new ExchangeRatesException(
                    sprintf('Invalid tax-point reference date "%s".', $trimmedDate),
                    0,
                    $e
                );
            }
        }

        try {
            $response = $this->httpClient->get(
                $endpointUrl,
                ['Accept' => 'application/xml, text/xml', 'User-Agent' => 'Ammonly/1.0'],
                5
            );
        } catch (IntegrationNetworkException | InvalidArgumentException $e) {
            throw new ExchangeRatesException('Failed to connect to ECB Exchange Rates API: ' . $e->getMessage(), 0, $e);
        }

        if ($response['status'] !== 200) {
            throw new ExchangeRatesException(sprintf('ECB API returned HTTP status %d.', $response['status']));
        }

        return $this->parseXmlPayload($response['body'], $anchor);
    }

    private const int MAX_XML_BYTES = 1_048_576;

    /**
     * @return array{
     *     table: string,
     *     effective_date: string,
     *     rates: array<string, float>,
     *     rates_decimal: array<string, string>
     * }
     */
    private function parseXmlPayload(string $xmlBody, ?DateTimeImmutable $beforeAnchor = null): array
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

        [$effectiveDate, $rates, $ratesDecimal] = $this->extractCubeRates($xml, $beforeAnchor);
        if (count($rates) <= 1) {
            throw new ExchangeRatesException('ECB XML feed did not contain any valid currency quotes.');
        }
        $date = $effectiveDate !== '' ? $effectiveDate : date('Y-m-d');

        return [
            'table'          => 'ECB/' . $date,
            'effective_date' => $date,
            'rates'          => $rates,
            'rates_decimal'  => $ratesDecimal,
        ];
    }

    /**
     * @return array{0: string, 1: array<string, float>, 2: array<string, string>}
     */
    private function extractCubeRates(SimpleXMLElement $xml, ?DateTimeImmutable $beforeAnchor): array
    {
        $datedSnapshots = $this->collectDatedSnapshots($xml);
        if ($datedSnapshots === []) {
            return $this->extractUndatedFallbackRates($xml, $beforeAnchor);
        }

        krsort($datedSnapshots, SORT_STRING);
        if ($beforeAnchor === null) {
            $latestDate = (string) array_key_first($datedSnapshots);

            return [$latestDate, $datedSnapshots[$latestDate][0], $datedSnapshots[$latestDate][1]];
        }

        return $this->selectSnapshotBeforeAnchor($datedSnapshots, $beforeAnchor);
    }

    /**
     * @return array<string, array{0: array<string, float>, 1: array<string, string>}>
     */
    private function collectDatedSnapshots(SimpleXMLElement $xml): array
    {
        $snapshots = [];
        foreach ($xml->xpath('//*[local-name()="Cube"][@time]') ?: [] as $timeCube) {
            if (!$timeCube instanceof SimpleXMLElement) {
                continue;
            }
            $time = trim((string) ($timeCube->attributes()['time'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $time) !== 1) {
                continue;
            }
            [$r, $d] = $this->extractSingleCubeEntries($timeCube);
            if (count($r) > 1) {
                $snapshots[$time] = [$r, $d];
            }
        }

        return $snapshots;
    }

    /**
     * @return array{0: array<string, float>, 1: array<string, string>}
     */
    private function extractSingleCubeEntries(SimpleXMLElement $timeCube): array
    {
        $r = ['EUR' => 1.0];
        $d = ['EUR' => '1.000000'];
        foreach ($timeCube->xpath('./*[local-name()="Cube"][@currency]') ?: [] as $entry) {
            if ($entry instanceof SimpleXMLElement) {
                $this->applyQuoteEntry($entry, $r, $d);
            }
        }

        return [$r, $d];
    }

    /**
     * @return array{0: string, 1: array<string, float>, 2: array<string, string>}
     */
    private function extractUndatedFallbackRates(SimpleXMLElement $xml, ?DateTimeImmutable $beforeAnchor): array
    {
        if ($beforeAnchor !== null) {
            throw new ExchangeRatesException(
                'ECB XML feed lacks dated snapshots required for pre-tax-point lookup.'
            );
        }
        $fallbackRates = ['EUR' => 1.0];
        $fallbackDecimals = ['EUR' => '1.000000'];
        foreach ($xml->xpath('//*[local-name()="Cube"][@currency]') ?: [] as $cube) {
            if ($cube instanceof SimpleXMLElement) {
                $this->applyQuoteEntry($cube, $fallbackRates, $fallbackDecimals);
            }
        }

        return ['', $fallbackRates, $fallbackDecimals];
    }

    /**
     * @param array<string, array{0: array<string, float>, 1: array<string, string>}> $datedSnapshots
     * @return array{0: string, 1: array<string, float>, 2: array<string, string>}
     */
    private function selectSnapshotBeforeAnchor(array $datedSnapshots, DateTimeImmutable $beforeAnchor): array
    {
        $maxExclusive = $beforeAnchor->format('Y-m-d');
        $minInclusive = $beforeAnchor->modify(sprintf('-%d days', self::MAX_LOOKBACK_DAYS))->format('Y-m-d');
        foreach ($datedSnapshots as $snapDate => [$r, $d]) {
            if ($snapDate < $maxExclusive && $snapDate >= $minInclusive) {
                return [$snapDate, $r, $d];
            }
        }

        throw new ExchangeRatesException(sprintf(
            'No published ECB reference exchange rate found within %d days preceding %s.',
            self::MAX_LOOKBACK_DAYS,
            $maxExclusive
        ));
    }

    /**
     * @param array<string, float>  $rates
     * @param array<string, string> $ratesDecimal
     */
    private function applyQuoteEntry(SimpleXMLElement $cube, array &$rates, array &$ratesDecimal): void
    {
        $attrs = $cube->attributes();
        $code = isset($attrs['currency']) ? strtoupper(trim((string) $attrs['currency'])) : '';
        $rawRate = isset($attrs['rate']) ? trim((string) $attrs['rate']) : '';
        if (preg_match('/^[A-Z]{3}$/', $code) === 1 && is_numeric($rawRate) && (float) $rawRate > 0.0) {
            $dec = BigDecimal::one()->dividedBy(BigDecimal::of($rawRate), 8, RoundingMode::HalfUp);
            $rates[$code] = (float) $dec->__toString();
            $ratesDecimal[$code] = $dec->__toString();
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
