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
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * NBP (National Bank of Poland) Exchange Rates API client (Table A - mid rates).
 *
 * Reads configuration strictly from the active tier's `{prefix}mod_integrations_records`
 * (`driver = 'nbp_rates_a'`, `status = 'active'`) using `SsrfProtectionClient` IP-pinning.
 */
final readonly class NbpExchangeRatesClient implements ExchangeRatesProviderInterface
{
    private const string DEFAULT_API_URL = '';
    private const int MAX_LOOKBACK_DAYS = 7;

    public function __construct(
        private SsrfProtectionClientInterface $httpClient = new SsrfProtectionClient(),
        private string $apiUrl = self::DEFAULT_API_URL,
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null
    ) {
    }

    public function getDriver(): string
    {
        return 'nbp_rates_a';
    }

    /**
     * Fetches Table A mid exchange rates (`1 <CODE> = mid PLN`, with `PLN = 1.0`).
     *
     * When `$beforeDate` (`YYYY-MM-DD`) is provided, walks backward up to 7 calendar days prior to
     * `$beforeDate` to locate the last published business-day Table A preceding the tax point date
     * (Art. 31a sec. 1 of the Polish VAT Act), preserving exact decimal strings in `rates_decimal`.
     *
     * @return array{
     *     table: string,
     *     effective_date: string,
     *     rates: array<string, float>,
     *     rates_decimal: array<string, string>
     * }
     * @throws ExchangeRatesException If integration is inactive or JSON payload is invalid.
     */
    public function fetchExchangeRates(?string $beforeDate = null): array
    {
        $endpointUrl = $this->resolveEndpointUrl();
        if ($endpointUrl === '') {
            throw new ExchangeRatesException('NBP Exchange Rates integration is not configured or inactive.');
        }

        $body = $beforeDate !== null && trim($beforeDate) !== ''
            ? $this->fetchBodyBeforeTaxPointDate($endpointUrl, trim($beforeDate))
            : $this->fetchSingleEndpointBody($endpointUrl);

        return $this->parseTablePayload($body);
    }

    private function fetchSingleEndpointBody(string $endpointUrl): string
    {
        try {
            $response = $this->httpClient->get(
                $endpointUrl,
                ['Accept' => 'application/json', 'User-Agent' => 'Ammonly/1.0'],
                5
            );
        } catch (IntegrationNetworkException | InvalidArgumentException $e) {
            throw new ExchangeRatesException('Failed to connect to NBP Exchange Rates API: ' . $e->getMessage(), 0, $e);
        }

        if ($response['status'] !== 200) {
            throw new ExchangeRatesException(sprintf('NBP API returned HTTP status %d.', $response['status']));
        }

        return $response['body'];
    }

    private function fetchBodyBeforeTaxPointDate(string $endpointUrl, string $beforeDate): string
    {
        try {
            $anchor = new DateTimeImmutable($beforeDate);
        } catch (Exception $e) {
            throw new ExchangeRatesException(sprintf('Invalid tax-point reference date "%s".', $beforeDate), 0, $e);
        }

        [$basePath, $query] = array_pad(explode('?', $endpointUrl, 2), 2, '');
        $trimmedBase = rtrim($basePath, '/');
        for ($offset = 1; $offset <= self::MAX_LOOKBACK_DAYS; $offset++) {
            $candidateDate = $anchor->modify(sprintf('-%d days', $offset))->format('Y-m-d');
            $datedUrl = $trimmedBase . '/' . $candidateDate . '/' . ($query !== '' ? ('?' . $query) : '');
            try {
                $response = $this->httpClient->get(
                    $datedUrl,
                    ['Accept' => 'application/json', 'User-Agent' => 'Ammonly/1.0'],
                    5
                );
            } catch (IntegrationNetworkException | InvalidArgumentException $e) {
                throw new ExchangeRatesException(
                    'Failed to connect to NBP Exchange Rates API: ' . $e->getMessage(),
                    0,
                    $e
                );
            }

            if ($response['status'] === 200) {
                return $response['body'];
            }
            if ($response['status'] !== 404) {
                throw new ExchangeRatesException(sprintf('NBP API returned HTTP status %d.', $response['status']));
            }
        }

        throw new ExchangeRatesException(sprintf(
            'No published NBP Table A exchange rate found within %d days preceding %s.',
            self::MAX_LOOKBACK_DAYS,
            $anchor->format('Y-m-d')
        ));
    }

    /**
     * @return array{
     *     table: string,
     *     effective_date: string,
     *     rates: array<string, float>,
     *     rates_decimal: array<string, string>
     * }
     */
    private function parseTablePayload(string $rawBody): array
    {
        /** @var array<int, array<string, mixed>>|null $data */
        $data = json_decode($rawBody, true);
        if (!is_array($data) || empty($data[0])) {
            throw new ExchangeRatesException('Invalid or empty response format from NBP API.');
        }

        $rawTokens = self::extractRawDecimalTokens($rawBody);
        $tableData = $data[0];
        $tableNo = (string) ($tableData['no'] ?? '');
        $effectiveDate = (string) ($tableData['effectiveDate'] ?? date('Y-m-d'));
        /** @var list<array{currency?: string, code?: string, mid?: float|int|string}> $rawRates */
        $rawRates = is_array($tableData['rates'] ?? null) ? $tableData['rates'] : [];

        $rates = ['PLN' => 1.0];
        $ratesDecimal = ['PLN' => '1.000000'];
        foreach ($rawRates as $rateRow) {
            $code = strtoupper(trim((string) ($rateRow['code'] ?? '')));
            if ($code === '' || !isset($rateRow['mid']) || !is_numeric($rateRow['mid'])) {
                continue;
            }
            $decimalStr = $rawTokens[$code]
                ?? rtrim(rtrim(number_format((float) $rateRow['mid'], 8, '.', ''), '0'), '.');
            $dec = BigDecimal::of($decimalStr);
            if ($dec->isGreaterThan(BigDecimal::zero())) {
                $rates[$code] = (float) $dec->__toString();
                $ratesDecimal[$code] = $dec->__toString();
            }
        }

        return [
            'table'          => $tableNo,
            'effective_date' => $effectiveDate,
            'rates'          => $rates,
            'rates_decimal'  => $ratesDecimal,
        ];
    }

    /** @return array<string, string> */
    private static function extractRawDecimalTokens(string $rawBody): array
    {
        $tokens = [];
        if (
            preg_match_all(
                '/"code"\s*:\s*"([A-Za-z]{3})"[^}]*?"mid"\s*:\s*(\d+(?:\.\d+)?)/s',
                $rawBody,
                $matches,
                PREG_SET_ORDER
            ) > 0
        ) {
            foreach ($matches as $m) {
                $tokens[strtoupper($m[1])] = $m[2];
            }
        }

        return $tokens;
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
            error_log('[NbpExchangeRatesClient] Failed to load integration config: ' . $e->getMessage());
        }

        return '';
    }
}
