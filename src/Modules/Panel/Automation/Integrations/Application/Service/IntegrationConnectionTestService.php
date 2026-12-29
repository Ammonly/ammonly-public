<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Exception\ExchangeRatesException;
use App\Modules\Panel\Automation\Integrations\Domain\Exception\IntegrationNetworkException;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Currency\EcbExchangeRatesClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Currency\NbpExchangeRatesClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Repository\SqlIntegrationDiagnosticRepository;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Tax\EcTedbVatRatesClient;
use Exception;
use PDO;

/**
 * Executes SSRF-pinned live diagnostic connectivity tests for `#80 Integrations` records
 * and persists `last_tested_at`, `last_test_status`, and `last_test_response` on the target tier.
 */
final readonly class IntegrationConnectionTestService
{
    private const array SELF_HOSTED_FEEDS = ['ceneo_feed', 'google_merchant_feed', 'ai_commerce_feed'];
    private const array POST_OR_QUERY_ONLY_DRIVERS = ['indexnow', 'urlhaus', 'haveibeenpwned'];

    private SqlIntegrationDiagnosticRepository $repository;

    public function __construct(
        ?PDO $pdo = null,
        ?string $tablePrefix = null,
        private SsrfProtectionClientInterface $httpClient = new SsrfProtectionClient(),
        ?SqlIntegrationDiagnosticRepository $repository = null
    ) {
        $this->repository = $repository ?? new SqlIntegrationDiagnosticRepository($pdo, $tablePrefix);
    }

    /** @return array<string, mixed>|null */
    public function findIntegrationMetadata(int $integrationId, ?string $requestedTier = null): ?array
    {
        [, $prefix, $conn] = $this->repository->resolveTierScope($requestedTier);

        return ($conn !== null && $integrationId > 0)
            ? $this->repository->findActiveRecordById($conn, $prefix, $integrationId)
            : null;
    }

    /**
     * @return array{
     *     id: int,
     *     driver: string,
     *     tier: string,
     *     status: string,
     *     tested_at: string,
     *     message: string
     * }|null
     */
    public function testConnection(int $integrationId, ?string $requestedTier = null): ?array
    {
        [$tier, $prefix, $conn] = $this->repository->resolveTierScope($requestedTier);
        $row = ($conn !== null && $integrationId > 0)
            ? $this->repository->findActiveRecordById($conn, $prefix, $integrationId)
            : null;
        if ($row === null || $conn === null) {
            return null;
        }

        $driver = trim((string) ($row['driver'] ?? ''));
        $apiUrl = trim((string) ($row['api_url'] ?? ''));
        $apiKey = trim((string) ($row['api_key'] ?? ''));
        [$ok, $message] = $this->probeIntegration($driver, $apiUrl, $apiKey, $conn, $prefix);

        $testedAt = date('Y-m-d H:i:s');
        $statusLabel = $ok ? 'success' : 'failed';
        $this->repository->persistDiagnosticResult($conn, $prefix, $integrationId, $testedAt, $statusLabel, $message);

        return [
            'id'        => $integrationId,
            'driver'    => $driver,
            'tier'      => $tier->value,
            'status'    => $statusLabel,
            'tested_at' => $testedAt,
            'message'   => $message,
        ];
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function probeIntegration(
        string $driver,
        string $apiUrl,
        string $apiKey,
        PDO $conn,
        string $prefix
    ): array {
        if (in_array($driver, self::SELF_HOSTED_FEEDS, true)) {
            return [true, sprintf('Self-hosted storefront feed (%s) is ready.', $driver)];
        }
        $missingMsg = $this->validateRequiredCredentials($driver, $apiUrl, $apiKey);

        return $missingMsg !== null
            ? [false, $missingMsg]
            : $this->executeExternalProbe($driver, $apiUrl, $conn, $prefix);
    }

    private function validateRequiredCredentials(string $driver, string $apiUrl, string $apiKey): ?string
    {
        if ($apiUrl === '') {
            return 'Integration endpoint URL (api_url) is not configured.';
        }
        $invalidIndexNowKey = $driver === 'indexnow' && ($apiKey === '' || str_starts_with($apiKey, 'demo_key_'));

        return $invalidIndexNowKey ? 'IndexNow verification key (api_key) is not configured.' : null;
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function executeExternalProbe(string $driver, string $apiUrl, PDO $conn, string $prefix): array
    {
        try {
            $customResult = $this->executeDedicatedDriverProbe($driver, $apiUrl, $conn, $prefix);
            if ($customResult !== null) {
                return $customResult;
            }

            $resp = $this->httpClient->get($apiUrl, ['User-Agent' => 'Ammonly/1.0'], 5);

            return $this->evaluateHttpProbeStatus($driver, $resp['status']);
        } catch (ExchangeRatesException | IntegrationNetworkException $e) {
            $errMsg = substr('Connection test failed: ' . $e->getMessage(), 0, 500);
        } catch (Exception $e) {
            error_log('[IntegrationConnectionTestService] Probe error: ' . $e->getMessage());
            $errMsg = 'Connection test failed due to an unexpected transport error.';
        }

        return [false, $errMsg];
    }

    /**
     * @return ?array{0: bool, 1: string}
     */
    private function executeDedicatedDriverProbe(string $driver, string $apiUrl, PDO $conn, string $prefix): ?array
    {
        if ($driver === 'nbp_rates_a' || $driver === 'ecb_rates') {
            return $this->probeExchangeRateProvider($driver, $apiUrl, $conn, $prefix);
        }
        if ($driver === EcTedbVatRatesClient::DRIVER_KEY) {
            return $this->probeTedbVatRatesProvider($apiUrl, $conn, $prefix);
        }

        return null;
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function evaluateHttpProbeStatus(string $driver, int $status): array
    {
        $isReachable = ($status >= 200 && $status < 300)
            || (in_array($driver, self::POST_OR_QUERY_ONLY_DRIVERS, true) && in_array($status, [400, 405], true));

        return $isReachable
            ? [true, sprintf('Endpoint responded with HTTP %d.', $status)]
            : [false, sprintf('Endpoint returned HTTP %d (verify URL and credentials).', $status)];
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function probeExchangeRateProvider(string $driver, string $apiUrl, PDO $conn, string $prefix): array
    {
        $lowerDriver = strtolower(trim($driver));
        if (str_starts_with($lowerDriver, 'ecb')) {
            $client = new EcbExchangeRatesClient($this->httpClient, $apiUrl, $conn, $prefix);
            $label = 'ECB';
        } elseif (str_starts_with($lowerDriver, 'nbp')) {
            $client = new NbpExchangeRatesClient($this->httpClient, $apiUrl, $conn, $prefix);
            $label = 'NBP';
        } else {
            return [false, sprintf('Unsupported exchange rate driver "%s".', $driver)];
        }
        $res = $client->fetchExchangeRates();

        $msg = sprintf(
            '%s %s (%s) verified (%d rates).',
            $label,
            $res['table'],
            $res['effective_date'],
            count($res['rates'])
        );

        return [true, $msg];
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function probeTedbVatRatesProvider(string $apiUrl, PDO $conn, string $prefix): array
    {
        $client = new EcTedbVatRatesClient($this->httpClient, $apiUrl, $conn, $prefix);
        $res = $client->fetchEuVatRates();
        $msg = sprintf(
            'EC TEDB (%s) verified (%d member states).',
            $res['situation_on'],
            count($res['rates_by_country'])
        );

        return [true, $msg];
    }
}
