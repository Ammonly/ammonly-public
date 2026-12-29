<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Seo\Application\Service\IndexNowPingService;
use App\Core\Tier\Application\Service\TierSearchIndexingPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Cms\Start\Pages\Application\Service\ContentVersionManagerService;
use App\Modules\Cms\Start\Pages\Infrastructure\Repository\SqlContentVersionRepository;
use App\Modules\Cms\Start\Pages\Infrastructure\Repository\SqlCmsPageRepository;
use PDO;
use PDOException;

/**
 * Captures immutable content snapshots in `{prefix}core_content_versions` on CMS Page / Plugin save
 * and triggers gated `IndexNow` search-engine notification on any indexable tier when a public page is published.
 */
final readonly class CmsContentVersionLifecycleHook implements RecordLifecycleHookInterface
{
    private const array SNAPSHOT_FIELDS = [
        'title', 'subtitle', 'excerpt', 'content',
        'meta_title', 'meta_description', 'content_html', 'params_json',
    ];

    public function __construct(
        private PDO $pdo,
        private ?IndexNowPingService $indexNowService = null,
        private ?string $storeBaseUrlOverride = null,
    ) {
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        return ContentVersionManagerService::resolveEntityType($moduleName) !== null
            && in_array($phase, ['after_create', 'after_update'], true);
    }

    public function handle(RecordLifecycleHookContext $context): array
    {
        $shopPrefix = CmsTierContext::prefix();
        $recordId = $context->recordId ?? 0;
        $entityType = ContentVersionManagerService::resolveEntityType($context->module->name);
        if ($recordId <= 0 || $entityType === null) {
            return $context->payload;
        }

        $merged = array_merge($context->snapshot ?? [], $context->payload);
        $snapshot = [];
        foreach (self::SNAPSHOT_FIELDS as $field) {
            if (array_key_exists($field, $merged) && is_scalar($merged[$field])) {
                $snapshot[$field] = (string) $merged[$field];
            }
        }
        if ($snapshot === []) {
            return $context->payload;
        }

        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($context->module->tableName))) ?? $shopPrefix;
        $note = $context->phase === 'after_create' ? 'Initial version' : null;
        try {
            $manager = new ContentVersionManagerService(new SqlContentVersionRepository($this->pdo, $prefix));
            $manager->captureSnapshot(
                $entityType,
                $recordId,
                $snapshot,
                max(1, $context->actorContext->actorUserId),
                $note
            );
        } catch (PDOException $e) {
            $sqlState = (string) $e->getCode();
            if ($sqlState !== '42S02' && $sqlState !== 'HY000') {
                throw $e;
            }
        }

        $targetTier = AppTier::tryFromPrefix($prefix);
        if ($entityType === 'page' && $targetTier !== null && !$targetTier->isControlPlane()) {
            $this->pingIndexNowForPublishedPage($recordId, $merged, $targetTier);
        }

        return $context->payload;
    }

    /** @param array<string, mixed> $merged */
    private function pingIndexNowForPublishedPage(int $recordId, array $merged, AppTier $tier): void
    {
        $isActive = ((int) ($merged['is_active'] ?? 1)) === 1 && ((int) ($merged['special_access'] ?? 1)) === 1;
        $tokens = \App\Core\Security\Tier\Policy\VisibilityAccessEvaluator::parseAccessTokens(
            $merged['view_access'] ?? 'guest'
        );
        $isUnscopedGuest = in_array('guest', $tokens, true)
            && empty($merged['allowed_profile_ids'])
            && empty($merged['allowed_access_ids']);
        $isPublic = $isUnscopedGuest && stripos((string) ($merged['meta_robots'] ?? ''), 'noindex') === false;
        $baseUrl = rtrim(trim($this->storeBaseUrlOverride
            ?? (string) (getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? ''))), '/');
        $host = $baseUrl !== '' ? (string) parse_url($baseUrl, PHP_URL_HOST) : '';
        if (
            !$isActive || !$isPublic || $host === ''
            || !(new TierSearchIndexingPolicy($this->pdo))->isTierIndexable($tier)
        ) {
            return;
        }

        try {
            $page = (new SqlCmsPageRepository($this->pdo, $tier->prefix() . 'mod_pages_records'))
                ->findById($recordId);
            if ($page !== null) {
                $tierRoute = rtrim($tier->route(), '/');
                $relPath = $page->canonicalUrl ?: ($tierRoute . '/page/' . rawurlencode($page->slug));
                $fullUrl = str_starts_with($relPath, 'http') ? $relPath : $baseUrl . '/' . ltrim($relPath, '/');
                ($this->indexNowService ?? new IndexNowPingService($this->pdo, tier: $tier))
                    ->pingUrls($host, [$fullUrl]);
            }
        } catch (PDOException $e) {
            error_log('[CmsContentVersionLifecycleHook] IndexNow ping skipped: ' . $e->getMessage());
        }
    }
}
