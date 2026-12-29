<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencySyncService;
use App\Modules\Panel\Finance\Currencies\Infrastructure\Repository\SqlCurrencyRepository;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Currency\TierExchangeRatesProviderResolver;
use PDO;

/**
 * Autonomous per-tier CRON task (`30 16 * * 1-5`) synchronizing active currency exchange rates.
 *
 * Strictly checks the local tier's `{prefix}mod_integrations_records` first: when neither
 * `nbp_rates_a` nor `ecb_rates` is `active` on the tier, exits immediately with zero network traffic.
 */
final readonly class SyncCurrencyRatesTask implements CronTaskInterface
{
    public function __construct(
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null,
        private ?TierExchangeRatesProviderResolver $providerResolver = null,
        private ?CurrencySyncService $syncService = null
    ) {
    }

    public function run(): string
    {
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (!$pdo instanceof PDO && $this->providerResolver === null) {
            return 'SyncCurrencyRatesTask skipped: database connection unavailable.';
        }

        $prefix = $this->tablePrefix ?? (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        $resolver = $this->providerResolver ?? new TierExchangeRatesProviderResolver($pdo, $prefix);
        if (!$resolver->hasActiveProvider()) {
            return sprintf('SyncCurrencyRatesTask skipped on prefix %s: no active currency integration.', $prefix);
        }

        $service = $this->syncService ?? new CurrencySyncService(
            $resolver,
            new SqlCurrencyRepository($pdo, $prefix)
        );
        $result = $service->syncRates();

        return sprintf(
            'Synchronized %d currency rate(s) on %s via %s (%s, %s, base=%s).',
            $result['updated_count'],
            $prefix,
            $result['source'],
            $result['table'],
            $result['effective_date'],
            $result['base_currency']
        );
    }
}
