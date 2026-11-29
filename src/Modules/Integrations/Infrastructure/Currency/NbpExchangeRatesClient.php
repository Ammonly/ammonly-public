<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Integrations\Infrastructure\Currency;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Modules\Integrations\Domain\Exception\ExchangeRatesException;
use App\Modules\Integrations\Domain\Exception\IntegrationNetworkException;
use App\Modules\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use Exception;
use PDO;

/**
 * NBP (Narodowy Bank Polski) Exchange Rates API client (Table A - mid rates).
 */
final readonly class NbpExchangeRatesClient implements ExchangeRatesProviderInterface
{
    private const string DEFAULT_API_URL = '';

    public function __construct(
        private SsrfProtectionClientInterface $httpClient = new SsrfProtectionClient(),
        private string $apiUrl = self::DEFAULT_API_URL,
        private ?PDO $pdo = null
    ) {
    }

    public function getDriver(): string
    {
        return 'nbp_rates_a';
    }

    /**
     * Fetches Table A mid exchange rates from NBP REST API.
     *
     * @return array{table: string, effective_date: string, rates: array<string, float>}
     * @throws ExchangeRatesException If JSON payload is invalid or empty.
     */
    public function fetchExchangeRates(): array
    {
        $endpointUrl = $this->resolveEndpointUrl();
        if ($endpointUrl === '') {
            throw new ExchangeRatesException('NBP Exchange Rates integration is not configured or inactive.');
        }

        try {
            $response = $this->httpClient->get(
                $endpointUrl,
                ['Accept' => 'application/json', 'User-Agent' => 'Ammonly/1.0'],
                5
            );
        } catch (IntegrationNetworkException $e) {
            throw new ExchangeRatesException('Failed to connect to NBP Exchange Rates API: ' . $e->getMessage(), 0, $e);
        }

        if ($response['status'] !== 200) {
            throw new ExchangeRatesException(sprintf('NBP API returned HTTP status %d.', $response['status']));
        }

        /** @var array<int, array<string, mixed>>|null $data */
        $data = json_decode($response['body'], true);
        if (!is_array($data) || empty($data[0])) {
            throw new ExchangeRatesException('Invalid or empty response format from NBP API.');
        }

        $tableData = $data[0];
        $tableNo = (string) ($tableData['no'] ?? '');
        $effectiveDate = (string) ($tableData['effectiveDate'] ?? date('Y-m-d'));
        /** @var list<array{currency: string, code: string, mid: float}> $rawRates */
        $rawRates = is_array($tableData['rates'] ?? null) ? $tableData['rates'] : [];

        $rates = ['PLN' => 1.0];
        foreach ($rawRates as $rateRow) {
            $code = strtoupper(trim((string) ($rateRow['code'] ?? '')));
            $mid = (float) ($rateRow['mid'] ?? 0.0);
            if ($code !== '' && $mid > 0.0) {
                $rates[$code] = $mid;
            }
        }

        return [
            'table' => $tableNo,
            'effective_date' => $effectiveDate,
            'rates' => $rates,
        ];
    }

    private function resolveEndpointUrl(): string
    {
        $direct = trim($this->apiUrl);
        if ($direct !== '' || $this->pdo === null) {
            return $direct;
        }

        try {
            $tbl = AppTier::from('panel')->moduleTable('integrations');
            $stmt = $this->pdo->prepare(
                "SELECT status, api_url FROM `{$tbl}` "
                . 'WHERE driver = :driver AND special_access = 1 LIMIT 1'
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
