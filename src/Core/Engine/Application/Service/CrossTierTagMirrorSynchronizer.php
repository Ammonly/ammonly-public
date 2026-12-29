<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\EngineTagCatalogRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineTagCatalogRepository;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use Closure;
use PDO;
use PDOException;

/**
 * Enqueues canonical `(module_name, group_name, value/label)` tag catalog mutations into the active tier's
 * `{prefix}core_sync_outbox` without executing direct cross-prefix SQL across sibling tiers on `$this->pdo`.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class CrossTierTagMirrorSynchronizer
{
    private const string SYNC_MODULE = 'core_tag_values';

    private ?PDO $pdo;
    private EngineTagCatalogRepositoryInterface $catalogRepository;

    /**
     * @param (Closure(string): bool)|null              $tableExists
     * @param (Closure(string, int): string)|null       $resolveLinkTable
     * @param (Closure(string, int, string): void)|null $purgeLinks
     */
    public function __construct(
        PDO|EngineTagCatalogRepositoryInterface $pdo,
        private string $tablePrefix,
        private ?Closure $tableExists = null,
        private ?Closure $resolveLinkTable = null,
        private ?Closure $purgeLinks = null,
        ?EngineTagCatalogRepositoryInterface $catalogRepository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->catalogRepository = $catalogRepository
            ?? ($pdo instanceof EngineTagCatalogRepositoryInterface
                ? $pdo
                : new SqlEngineTagCatalogRepository($pdo, $tablePrefix));
    }

    /** @param array<string, mixed> $tag */
    public function mirrorTagValueAcrossTiers(array $tag): void
    {
        $sourceCtx = $this->resolveCanonicalSourceContext(
            (int) ($tag['module_id'] ?? 0),
            (int) ($tag['tag_group_id'] ?? 0)
        );
        if ($sourceCtx === null) {
            return;
        }

        $this->enqueueTagSyncEvent(max(0, (int) ($tag['id'] ?? 0)), 'upsert', [
            'module_name'    => $sourceCtx['module_name'],
            'group_name'     => $sourceCtx['group_name'],
            'value'          => (string) ($tag['value'] ?? ''),
            'label'          => (string) ($tag['label'] ?? ''),
            'color'          => (string) ($tag['color'] ?? 'blue'),
            'sort_order'     => (int) ($tag['sort_order'] ?? 10),
            'special_access' => (int) ($tag['special_access'] ?? 1),
        ]);
    }

    /** @param array{label: string, value: string, color: string, special_access: int} $fields */
    public function updateCanonicalTagAcrossSiblings(
        int $moduleId,
        int $groupId,
        string $matchValue,
        string $matchLabel,
        array $fields,
    ): void {
        $sourceCtx = $this->resolveCanonicalSourceContext($moduleId, $groupId);
        if ($sourceCtx === null) {
            return;
        }

        $this->enqueueTagSyncEvent(0, 'update', [
            'module_name'    => $sourceCtx['module_name'],
            'group_name'     => $sourceCtx['group_name'],
            'match_value'    => $matchValue,
            'match_label'    => $matchLabel,
            'label'          => $fields['label'],
            'value'          => $fields['value'],
            'color'          => $fields['color'],
            'special_access' => $fields['special_access'],
        ]);
    }

    public function deleteCanonicalTagAcrossSiblings(
        int $moduleId,
        int $groupId,
        string $matchValue,
        string $deletedLabel,
    ): void {
        $sourceCtx = $this->resolveCanonicalSourceContext($moduleId, $groupId);
        if ($sourceCtx === null) {
            return;
        }

        $this->enqueueTagSyncEvent(0, 'delete', [
            'module_name' => $sourceCtx['module_name'],
            'group_name'  => $sourceCtx['group_name'],
            'match_value' => $matchValue,
            'match_label' => $deletedLabel,
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function enqueueTagSyncEvent(int $recordId, string $operation, array $payload): void
    {
        $unusedClosures = [$this->tableExists, $this->resolveLinkTable, $this->purgeLinks];
        unset($unusedClosures);
        if ($this->pdo === null) {
            return;
        }
        try {
            $outbox = new SqlCoreSyncOutboxRepository($this->pdo, $this->tablePrefix);
            if ($outbox->hasOutboxTable()) {
                $outbox->enqueue(self::SYNC_MODULE, $recordId, $operation, $payload);
            }
        } catch (PDOException $e) {
            error_log('[CrossTierTagMirrorSynchronizer] Outbox enqueue skipped: ' . $e->getMessage());
        }
    }

    /** @return array{module_name: string, group_name: string}|null */
    private function resolveCanonicalSourceContext(int $moduleId, int $groupId): ?array
    {
        return $this->catalogRepository->resolveCanonicalSourceContext($moduleId, $groupId);
    }
}
