<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Tax\EcTedbVatRatesClient;
use App\Modules\Panel\Finance\Taxes\Application\Service\EuOssVatRateSyncService;
use PDO;

/**
 * Autonomous per-tier CRON task synchronizing official EU OSS destination VAT rates
 * from the European Commission TEDB (`eu_tedb_vat`) into `{prefix}mod_tax_rates_records`.
 *
 * Exits immediately with zero external network traffic when `eu_tedb_vat` is `inactive`.
 */
final readonly class SyncEuOssVatRatesTask implements CronTaskInterface
{
    public function __construct(
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null,
        private ?EcTedbVatRatesClient $tedbClient = null,
        private ?EuOssVatRateSyncService $syncService = null,
    ) {
    }

    public function run(): string
    {
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (!$pdo instanceof PDO) {
            return 'SyncEuOssVatRatesTask skipped: database connection unavailable.';
        }

        $prefix = $this->tablePrefix ?? (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        $client = $this->tedbClient ?? new EcTedbVatRatesClient(pdo: $pdo, tablePrefix: $prefix);
        if (!$client->hasActiveIntegration()) {
            return sprintf('SyncEuOssVatRatesTask skipped on prefix %s: eu_tedb_vat integration is inactive.', $prefix);
        }

        $service = $this->syncService ?? new EuOssVatRateSyncService($client, $pdo, $prefix);
        $result = $service->syncOssRates();

        return sprintf(
            'Synchronized %d EU OSS VAT rate(s) across %d member states on %s via %s (%s).',
            $result['upserted_count'],
            $result['countries_count'],
            $prefix,
            $result['source'],
            $result['situation_on']
        );
    }
}
