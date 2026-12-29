<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Currency;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Modules\Panel\Automation\Integrations\Domain\Exception\ExchangeRatesException;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use Exception;
use PDO;

/**
 * Resolves the single active currency exchange rate provider (`nbp_rates_a` or `ecb_rates`)
 * strictly from the active tier's `{prefix}mod_integrations_records` table.
 */
final readonly class TierExchangeRatesProviderResolver implements ExchangeRatesProviderInterface
{
    public const array CURRENCY_DRIVERS = ['nbp_rates_a', 'ecb_rates'];

    public function __construct(
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null,
        private SsrfProtectionClientInterface $httpClient = new SsrfProtectionClient()
    ) {
    }

    public function getDriver(): string
    {
        return $this->getActiveIntegrationSummary()['driver'] ?? 'inactive';
    }

    public function hasActiveProvider(): bool
    {
        return $this->getActiveIntegrationSummary() !== null;
    }

    /**
     * Returns metadata about the active exchange-rate integration on the tier, or null if none is active.
     *
     * @return array{driver: string, name: string, api_url: string, source_label: string}|null
     */
    public function getActiveIntegrationSummary(): ?array
    {
        $row = $this->fetchActiveIntegrationRow();
        $driver = is_array($row) ? trim((string) ($row['driver'] ?? '')) : '';
        $apiUrl = is_array($row) ? trim((string) ($row['api_url'] ?? '')) : '';
        if ($driver === '' || $apiUrl === '') {
            return null;
        }

        $lowerDriver = strtolower($driver);

        return [
            'driver'       => $driver,
            'name'         => trim((string) ($row['name'] ?? $driver)),
            'api_url'      => $apiUrl,
            'source_label' => match (true) {
                str_starts_with($lowerDriver, 'ecb') => 'ECB',
                str_starts_with($lowerDriver, 'nbp') => 'NBP',
                default                              => strtoupper($driver),
            },
        ];
    }

    /** @return array<string, mixed>|null */
    private function fetchActiveIntegrationRow(): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        try {
            $prefix = SqlIdentifierValidator::assertIdentifier(
                $this->tablePrefix ?? (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix()
            );
            $tbl = SqlIdentifierValidator::quote($prefix . 'mod_integrations_records');
            $stmt = $this->pdo->prepare(
                "SELECT `driver`, `name`, `api_url` FROM {$tbl} "
                . "WHERE `driver` IN ('nbp_rates_a', 'ecb_rates') "
                . "AND `status` = 'active' AND `special_access` = 1 "
                . 'ORDER BY `id` ASC LIMIT 1'
            );
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (Exception $e) {
            error_log('[TierExchangeRatesProviderResolver] ' . $e->getMessage());
            return null;
        }
    }

    public function fetchExchangeRates(?string $beforeDate = null): array
    {
        $summary = $this->getActiveIntegrationSummary();
        if ($summary === null) {
            throw new ExchangeRatesException(
                'No active currency exchange rate integration on this tier. '
                . 'Enable NBP or ECB in #80 Integrations before synchronizing rates.'
            );
        }

        $client = $summary['driver'] === 'ecb_rates'
            ? new EcbExchangeRatesClient($this->httpClient, $summary['api_url'], $this->pdo, $this->tablePrefix)
            : new NbpExchangeRatesClient($this->httpClient, $summary['api_url'], $this->pdo, $this->tablePrefix);

        return $client->fetchExchangeRates($beforeDate);
    }
}
