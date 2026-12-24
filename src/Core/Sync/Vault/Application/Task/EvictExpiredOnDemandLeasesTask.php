<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Application\Service\PostSyncEvictionService;
use App\Core\Tier\Application\Service\LocalHostingTierResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use LogicException;
use PDO;

/**
 * Every-minute CRON task sweeping expired hydration leases, ended user sessions, consumed newsletter
 * tokens, and expired `is_ephemeral = 1` rows across `On-Demand` tiers.
 *
 * @package App\Core\Sync\Vault\Application\Task
 */
final readonly class EvictExpiredOnDemandLeasesTask implements CronTaskInterface
{
    public function __construct(
        private ?PDO $pdo = null,
        private ?AppTier $activeTier = null,
        private ?string $storageRoot = null,
    ) {
    }

    public function run(): string
    {
        $started = microtime(true);
        $pdo = $this->resolvePdo();
        $tier = $this->activeTier ?? (new TierPrefixResolver(pdo: $pdo))->resolveTier();
        $policy = new TierResidencyPolicy($pdo);
        $evictor = new PostSyncEvictionService($pdo, $policy, $this->storageRoot);

        $targets = $this->resolveSweepTargets($tier, $pdo);
        $evictedTotal = 0;
        foreach ($targets as $targetTier) {
            $evictedTotal += $evictor->sweepExpiredLeasesAndRecords($targetTier);
        }

        $durationMs = (int) round((microtime(true) - $started) * 1000);

        return sprintf(
            'EvictExpiredOnDemandLeasesTask completed in %d ms (tiers=%d, evicted=%d).',
            $durationMs,
            count($targets),
            $evictedTotal
        );
    }

    /** @return list<AppTier> */
    private function resolveSweepTargets(AppTier $executingTier, PDO $pdo): array
    {
        if (!$executingTier->isControlPlane()) {
            return [$executingTier];
        }

        $targets = [];
        foreach (TierRegistry::all() as $descriptor) {
            $candidate = AppTier::from($descriptor->name);
            if ($candidate->isControlPlane()) {
                continue;
            }
            if (LocalHostingTierResolver::isLocallyHosted($candidate, $pdo, 'core_ephemeral_leases')) {
                $targets[] = $candidate;
            }
        }

        return $targets;
    }

    private function resolvePdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $tier = $this->activeTier ?? AppTier::panel();
        $dbConfig = InstallerConfigLoader::resolveTierDbConfig($tier);
        $hasCreds = trim((string) ($dbConfig['username'] ?? $dbConfig['user'] ?? '')) !== '';
        $pdo = $hasCreds
            ? (new MultiDbRouter(['default' => $dbConfig]))->getConnection('default')
            : FallbackPdoResolver::resolveDefaultConnection();
        if ($pdo === null) {
            throw new LogicException('Unable to resolve database connection for EvictExpiredOnDemandLeasesTask.');
        }

        return $pdo;
    }
}
