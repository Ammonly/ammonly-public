<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Transformer\TagsTransformer;
use App\Core\Engine\Domain\Repository\EngineTagCatalogRepositoryInterface;
use App\Core\Engine\Domain\Repository\EngineTagLinkRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineTagCatalogRepository;
use App\Core\Engine\Infrastructure\Repository\SqlEngineTagLinkRepository;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use PDO;

/**
 * Handles physical per-module integer record-tag link tables ({prefix}mod_{module}_tags)
 * and canonical key-based cross-tier tag catalog synchronization (zero raw auto-increment ID mirroring).
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class TagLinkSynchronizer
{
    private string $tablePrefix;
    private EngineTagLinkRepositoryInterface $linkRepository;
    private CrossTierTagMirrorSynchronizer $mirrorSync;

    public function __construct(
        PDO|EngineTagLinkRepositoryInterface $pdo,
        string $tablePrefix,
        private TagsTransformer $transformer = new TagsTransformer(),
        ?EngineTagLinkRepositoryInterface $linkRepository = null,
        ?EngineTagCatalogRepositoryInterface $catalogRepository = null,
    ) {
        if (!TierRegistry::isValidPrefix($tablePrefix)) {
            throw new InvalidArgumentException('Invalid table prefix for tag link synchronizer.');
        }
        $this->tablePrefix = $tablePrefix;
        $rawPdo = $pdo instanceof PDO ? $pdo : new PDO('sqlite::memory:');
        $this->linkRepository = $linkRepository
            ?? ($pdo instanceof EngineTagLinkRepositoryInterface
                ? $pdo
                : new SqlEngineTagLinkRepository($rawPdo, $this->tablePrefix));
        $effectiveCatalogRepo = $catalogRepository ?? new SqlEngineTagCatalogRepository($rawPdo, $this->tablePrefix);
        $this->mirrorSync = new CrossTierTagMirrorSynchronizer(
            $pdo instanceof PDO ? $pdo : $effectiveCatalogRepo,
            $this->tablePrefix,
            fn(string $t): bool => $this->linkTableExists($t),
            fn(string $p, int $m): string => $this->linkRepository->resolveModuleTagLinkTableForPrefix($p, $m),
            function (string $l, int $v, string $lbl): void {
                $this->purgeTagLinksAndRefreshRecords($l, $v, $lbl);
            },
            $effectiveCatalogRepo
        );
    }

    /**
     * Resolves the physical per-module tag link table name (e.g. `t2_mod_companies_tags`).
     */
    public function resolveModuleTagLinkTable(int $moduleId): string
    {
        return $this->linkRepository->resolveModuleTagLinkTableForPrefix($this->tablePrefix, $moduleId);
    }

    /**
     * Checks whether the physical per-module tag link table already exists without executing DDL.
     */
    public function linkTableExists(string $linkTable): bool
    {
        return $this->linkRepository->linkTableExists($linkTable);
    }

    /**
     * Ensures the physical per-module tag link table `{prefix}mod_{module}_tags` exists.
     */
    public function ensureModuleTagLinkTable(string $linkTable): void
    {
        $this->linkRepository->ensureModuleTagLinkTable($linkTable);
    }

    /**
     * Synchronizes integer links `(record_id, tag_id)` in `{linkTable}`.
     *
     * @param list<int> $tagIds
     */
    public function syncRecordTagIds(string $linkTable, int $recordId, array $tagIds, int $actorUserId): void
    {
        $this->linkRepository->syncRecordTagIds($linkTable, $recordId, $tagIds, $actorUserId);
    }

    /**
     * @param list<mixed> $tagIds
     * @return array<int, int>
     */
    public function resolveTagUsageCounts(int $moduleId, array $tagIds): array
    {
        $linkTable = $this->resolveModuleTagLinkTable($moduleId);
        $ids = $this->filterPositiveIds($tagIds);
        if ($linkTable === '' || $ids === []) {
            return [];
        }

        return $this->linkRepository->fetchTagUsageCounts($linkTable, $ids);
    }

    /**
     * Resolves creator display names strictly from the active tier's own users table.
     *
     * @param list<mixed> $userIds
     * @return array<int, string>
     */
    public function resolveCreatorNames(array $userIds): array
    {
        $ids = $this->filterPositiveIds($userIds);
        if ($ids === []) {
            return [];
        }

        return $this->linkRepository->fetchTierCreatorNames($ids);
    }

    /**
     * Mirrors a newly created tag into sibling tiers strictly by canonical module name,
     * tag group name, and normalized tag value/label — never by raw auto-increment IDs.
     *
     * @param array<string, mixed> $tag
     */
    public function mirrorTagValueAcrossTiers(array $tag): void
    {
        $this->mirrorSync->mirrorTagValueAcrossTiers($tag);
    }

    /**
     * Updates a tag in the local tier by PK and synchronizes sibling tiers strictly by canonical key.
     *
     * @param array{label: string, value: string, color: string, special_access: int} $fields
     */
    public function updateTagAcrossTiers(
        int $groupId,
        int $valueId,
        array $fields,
        ?string $previousLabel = null,
        ?string $previousValue = null,
        ?int $moduleId = null,
    ): void {
        $existing = $this->linkRepository->findLocalTagSummaryRow($groupId, $valueId);
        $effectiveModuleId = $moduleId ?? (int) ($existing['module_id'] ?? 0);
        $matchLabel = $previousLabel ?? (string) ($existing['label'] ?? $fields['label']);
        $matchValue = $previousValue ?? (string) ($existing['value'] ?? $fields['value']);

        $this->linkRepository->updateLocalTagValue($groupId, $valueId, $fields);
        $this->mirrorSync->updateCanonicalTagAcrossSiblings(
            $effectiveModuleId,
            $groupId,
            $matchValue,
            $matchLabel,
            $fields
        );
    }

    public function deleteTagAcrossTiers(
        int $groupId,
        int $valueId,
        int $moduleId,
        string $deletedLabel,
        ?string $deletedValue = null,
    ): void {
        $existing = $this->linkRepository->findLocalTagSummaryRow($groupId, $valueId);
        $matchValue = $deletedValue ?? (string) ($existing['value'] ?? $deletedLabel);

        $linkTable = $this->resolveModuleTagLinkTable($moduleId);
        if ($linkTable !== '') {
            $this->purgeTagLinksAndRefreshRecords($linkTable, $valueId, $deletedLabel);
        }

        $this->linkRepository->deleteLocalTagValue($groupId, $valueId);
        $this->mirrorSync->deleteCanonicalTagAcrossSiblings($moduleId, $groupId, $matchValue, $deletedLabel);
    }

    private function purgeTagLinksAndRefreshRecords(string $linkTable, int $valueId, string $deletedLabel): void
    {
        $this->linkRepository->purgeTagLinksAndRefreshRecords(
            $linkTable,
            $valueId,
            $deletedLabel,
            fn(mixed $raw): array => $this->transformer->parseList($raw)
        );
    }

    /**
     * @param list<mixed> $rawIds
     * @return list<int>
     */
    private function filterPositiveIds(array $rawIds): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $rawIds),
            static fn(int $id): bool => $id > 0
        )));
    }
}
