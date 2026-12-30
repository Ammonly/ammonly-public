<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Seo\Application\Service\IndexNowPingService;
use App\Core\Sync\Infrastructure\Repository\SqlCmsCatalogReplicationProbeRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Commerce\Catalog\Application\Cron\CmsStockAlertNotificationCronJob;
use App\Core\Commerce\Catalog\Application\Service\CmsSearchDocumentIndexerService;
use App\Core\Commerce\Catalog\Infrastructure\Repository\SqlTierCatalogRepository;
use App\Core\Content\Settings\Infrastructure\Cache\CmsGlobalsDiskCache;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use PDO;

/**
 * Delta-aware post-replication side-effect coordinator for `WorkflowCmsTierReplicator`
 * and 1-minute `ReconcileCmsCartsAndInquiriesTask` catalog gating.
 *
 * Eliminates redundant 60-second full search-index rebuilds, false-positive `IndexNow` pings,
 * and stale Workspace stock overwrites while unacknowledged CMS orders sit in `t3_core_sync_outbox`.
 */
final readonly class CmsCatalogReplicationPostProcessor
{
    public static function hasPendingCmsOrderOutbox(?PDO $pdo): bool
    {
        return SqlCmsCatalogReplicationProbeRepository::hasPendingCmsOrderOutbox($pdo);
    }

    /**
     * Executes search indexing, stock alert notifications, cache invalidation, and `IndexNow` pings
     * strictly when catalog rows actually changed (`$mutatedCount > 0`) or the search index is empty.
     *
     * @param list<string> $changedProductSlugs
     */
    public static function runPostReplicationSideEffects(
        PDO $cmsPdo,
        int $mutatedCount,
        array $changedProductSlugs = [],
    ): void {
        if ($mutatedCount > 0) {
            CmsGlobalsDiskCache::invalidateAll();
            SqlTierCatalogRepository::resetCategorySnapshotCache();
        }
        $needsInitialSearchBuild = !SqlCmsCatalogReplicationProbeRepository::hasIndexedSearchDocuments($cmsPdo);
        if ($mutatedCount <= 0 && !$needsInitialSearchBuild) {
            return;
        }

        (new CmsSearchDocumentIndexerService())->rebuildIndex($cmsPdo, AppTier::cms()->prefix());
        $uniqueSlugs = array_values(array_unique(array_filter(array_map('trim', $changedProductSlugs))));
        $appUrl = trim((string) (getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? '')));
        if ($uniqueSlugs !== []) {
            (new CmsStockAlertNotificationCronJob(pdo: $cmsPdo, storeBaseUrl: $appUrl))->run();
        }
        $host = $appUrl !== '' ? (string) parse_url($appUrl, PHP_URL_HOST) : '';
        if ($host !== '' && $uniqueSlugs !== []) {
            $urls = array_map(
                static fn(string $slug): string => rtrim($appUrl, '/') . '/cms/p/' . rawurlencode($slug),
                array_slice($uniqueSlugs, 0, 50)
            );
            (new IndexNowPingService($cmsPdo, tier: AppTier::cms()))->pingUrls($host, $urls);
        }
    }

    /**
     * Determines whether the 1-minute Panel reconciliation task should run full catalog replication now.
     */
    public static function shouldReconcileCatalogOnCronTick(
        PDO $pdo,
        int $wsToCmsAcked = 0,
        ?string $stampFile = null,
        int $maxIdleSeconds = 900,
    ): bool {
        $activeDelta = $wsToCmsAcked > 0
            || SqlCmsCatalogReplicationProbeRepository::isCmsCatalogUnseeded($pdo)
            || SqlCmsCatalogReplicationProbeRepository::hasRecentWorkspaceCatalogOutbox($pdo);
        if ($activeDelta) {
            self::touchCatalogStamp($stampFile);

            return true;
        }
        $resolvedStamp = $stampFile ?? self::defaultCatalogStampPath();
        $mtime = is_file($resolvedStamp) ? @filemtime($resolvedStamp) : false;
        if ($mtime === false || (time() - $mtime) >= max(60, $maxIdleSeconds)) {
            self::touchCatalogStamp($resolvedStamp);

            return true;
        }

        return false;
    }

    private static function defaultCatalogStampPath(): string
    {
        return rtrim(InstanceConfigPaths::rootDir(), '/\\') . '/storage/cache/catalog_reconcile.stamp';
    }

    private static function touchCatalogStamp(?string $stampFile): void
    {
        $path = $stampFile ?? self::defaultCatalogStampPath();
        $dir = dirname($path);
        if (SafeDirectory::ensureIfWritable($dir, 0750)) {
            SafeDirectory::writeFileAtomically($path, (string) time(), 0640, 0750);
        }
    }
}
