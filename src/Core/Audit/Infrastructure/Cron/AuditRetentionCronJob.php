<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Infrastructure\Cron;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\AuditRetentionService;
use App\Core\Audit\Infrastructure\Repository\SqlAuditMaintenanceRepository;
use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\MultiDbRouter;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;

/**
 * Audit and Security Logs Retention Purge Cron Job.
 *
 * Implements CronTaskInterface to periodically prune expired audit, action, security,
 * and auth entries across all four canonical tiers (`p_`, `h_`, `c_`, `s_`).
 *
 * @package App\Core\Audit\Infrastructure\Cron
 */
final readonly class AuditRetentionCronJob implements CronTaskInterface
{
    /** @var list<string> Target tier prefixes pruned by this cron task. */
    private array $prefixes;

    /**
     * AuditRetentionCronJob constructor.
     *
     * @param AuditRetentionService|PDO|null $source       Audit retention service or PDO instance.
     * @param string|null                    $prefix       Optional single prefix override (null prunes all 4 tiers).
     * @param int                            $auditDays    Retention days for CRUD and action audit logs.
     * @param int                            $securityDays Retention days for security alert logs.
     * @param int                            $authDays     Retention days for user auth logs.
     */
    public function __construct(
        private AuditRetentionService|PDO|null $source = null,
        ?string                                $prefix = null,
        private int                            $auditDays = 180,
        private int                            $securityDays = 365,
        private int                            $authDays = 90,
    ) {
        if ($prefix !== null) {
            $this->prefixes = [SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix')];
        } else {
            $this->prefixes = array_map(
                static fn(AppTier $tier): string => $tier->prefix(),
                AppTier::allTiers()
            );
        }
    }

    /** {@inheritdoc} */
    public function run(): string
    {
        $service = $this->resolveService();
        $results = [];

        foreach ($this->prefixes as $tierPrefix) {
            $tierResults = $service->pruneExpiredLogs(
                $this->auditDays,
                $this->securityDays,
                $this->authDays,
                $tierPrefix
            );
            foreach ($tierResults as $table => $count) {
                $results[$tierPrefix . $table] = $count;
            }
        }

        $totalPruned = array_sum($results);
        $summary = [];
        foreach ($results as $table => $count) {
            $summary[] = "{$table}: {$count}";
        }

        return sprintf(
            'AuditRetention: pruned %d total record(s) (Retention: audit=%dd, security=%dd, auth=%dd). Details: %s',
            $totalPruned,
            $this->auditDays,
            $this->securityDays,
            $this->authDays,
            implode(', ', $summary)
        );
    }

    /**
     * Resolves an AuditRetentionService instance backed by AuditMaintenanceRepositoryInterface.
     */
    private function resolveService(): AuditRetentionService
    {
        if ($this->source instanceof AuditRetentionService) {
            return $this->source;
        }

        $primaryPrefix = $this->prefixes[0];
        if ($this->source instanceof PDO) {
            return new AuditRetentionService(
                new SqlAuditMaintenanceRepository($this->source, $primaryPrefix),
                $primaryPrefix
            );
        }

        $config = InstallerConfigLoader::load();
        $dbParams = $config['db'] ?? [];
        $router = new MultiDbRouter(['default' => $dbParams]);
        $pdo = $router->getConnection('default');

        return new AuditRetentionService(
            new SqlAuditMaintenanceRepository($pdo, $primaryPrefix),
            $primaryPrefix
        );
    }
}
