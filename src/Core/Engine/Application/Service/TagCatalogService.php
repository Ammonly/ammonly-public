<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\TagsTransformer;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineTagCatalogRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineTagCatalogRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use PDO;

/** Manages the system tag catalog, inline user tag creation, blocking governance, and per-module tag link tables. */
final readonly class TagCatalogService
{
    private const array ALLOWED_SPECIAL_ACCESS = [0, 1, 2, 3];

    private string $tablePrefix;
    private EngineTagCatalogRepositoryInterface $catalogRepository;
    private TagsTransformer $transformer;
    private TagLinkSynchronizer $linkSync;
    private TagCatalogServiceAccessPolicy $accessPolicy;

    public function __construct(
        PDO|EngineTagCatalogRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        ?TagsTransformer $transformer = null,
        ?TagLinkSynchronizer $linkSync = null,
        ?PermissionGuard $permissionGuard = null,
        ?EngineTagCatalogRepositoryInterface $catalogRepository = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!TierRegistry::isValidPrefix($resolvedPrefix)) {
            throw new InvalidArgumentException('Invalid table prefix for tag catalog service.');
        }
        $this->tablePrefix = $resolvedPrefix;
        $rawPdo = $pdo instanceof PDO ? $pdo : new PDO('sqlite::memory:');
        $this->catalogRepository = $catalogRepository
            ?? ($pdo instanceof EngineTagCatalogRepositoryInterface
                ? $pdo
                : new SqlEngineTagCatalogRepository($rawPdo, $this->tablePrefix));
        $this->transformer = $transformer ?? new TagsTransformer();
        $this->linkSync = $linkSync
            ?? new TagLinkSynchronizer(
                $rawPdo,
                $this->tablePrefix,
                $this->transformer,
                null,
                $this->catalogRepository
            );
        $this->accessPolicy = new TagCatalogServiceAccessPolicy(
            $pdo instanceof PDO ? $pdo : $this->catalogRepository,
            $this->tablePrefix,
            $permissionGuard,
            $this->catalogRepository
        );
    }

    /** @return list<array<string, mixed>> */
    public function listByGroupId(int $groupId, ?PermissionContext $context = null): array
    {
        $groupModName = $this->accessPolicy->resolveGroupModuleName($groupId);
        $this->accessPolicy->assertCatalogAccess($context, 'read_group', $groupModName);

        $rows = $this->catalogRepository->fetchTagsByGroupId($groupId);
        if ($rows === []) {
            return [];
        }
        $creators = $this->linkSync->resolveCreatorNames(array_column($rows, 'created_by'));
        $usageCounts = $this->linkSync->resolveTagUsageCounts(
            (int) ($rows[0]['module_id'] ?? 0),
            array_column($rows, 'id')
        );
        foreach ($rows as &$row) {
            $creatorId = (int) ($row['created_by'] ?? 0);
            $row['created_by_name'] = $creators[$creatorId] ?? ($creatorId > 0 ? "User #{$creatorId}" : 'System');
            $row['usage_count'] = $usageCounts[(int) ($row['id'] ?? 0)] ?? 0;
        }
        unset($row);

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function listActiveByModuleId(int $moduleId, ?PermissionContext $context = null): array
    {
        $modMeta = $this->accessPolicy->resolveModuleMetadata($moduleId);
        $this->accessPolicy->assertCatalogAccess($context, 'read_module', $modMeta['name'] ?? null);

        return $this->catalogRepository->fetchActiveTagsByModuleId($moduleId);
    }

    /** @return array<string, mixed> */
    public function createOrGetTag(
        int $moduleId, string $rawLabel, int $actorUserId = 1,
        ?int $groupId = null, string $color = 'blue', ?PermissionContext $context = null,
    ): array {
        $modName = $this->resolveTargetModuleName($moduleId, $groupId);
        $authCtx = $this->accessPolicy->assertCatalogAccess($context, 'create_tag', $modName);
        $effectiveUserId = $this->resolveEffectiveUserId($authCtx, $actorUserId);
        $label = trim((string) preg_replace('/\s+/u', ' ', $rawLabel));
        if ($label === '') {
            throw new InvalidArgumentException('Tag label cannot be empty.');
        }
        $targetGroupId = ($groupId !== null && $groupId > 0)
            ? $groupId
            : $this->ensureModuleTagGroupInternal($moduleId, $effectiveUserId);
        $existing = $this->findTagByLabel($targetGroupId, $moduleId, $label);
        if ($existing !== null) {
            if ((int) ($existing['special_access'] ?? 1) !== 1) {
                throw new InvalidArgumentException(
                    sprintf('Tag "%s" is blocked and cannot be used.', (string) $existing['label'])
                );
            }

            return $existing;
        }

        return $this->insertAndMirrorTag($targetGroupId, $moduleId, $label, $color, $effectiveUserId);
    }

    /** @param array<string, mixed> $data @return list<string>|null */
    public function validateAndPrepareRecordTags(
        int $moduleId, array &$data, int $actorUserId = 1, ?PermissionContext $context = null,
    ): ?array {
        if (!array_key_exists('tags', $data)) {
            return null;
        }
        $modMeta = $this->accessPolicy->resolveModuleMetadata($moduleId);
        $this->accessPolicy->assertCatalogAccess($context, 'create_tag', $modMeta['name'] ?? null);

        $canonical = [];
        foreach ($this->transformer->parseList($data['tags']) as $tagLabel) {
            $tagRow = $this->createOrGetTag($moduleId, $tagLabel, $actorUserId, null, 'blue', $context);
            $canonical[] = (string) $tagRow['label'];
        }
        $data['tags'] = implode(', ', $canonical);

        return $canonical;
    }

    /** @param list<string> $tagLabels @return list<int> */
    public function syncRecordTags(
        int $moduleId, int $recordId, array $tagLabels, int $actorUserId = 1, ?PermissionContext $context = null,
    ): array {
        $authCtx = $this->accessPolicy->assertRecordAccess($context, $moduleId, $recordId, 'edit');
        $effectiveUserId = $this->resolveEffectiveUserId($authCtx, $actorUserId);

        $linkTable = ($moduleId > 0 && $recordId > 0) ? $this->linkSync->resolveModuleTagLinkTable($moduleId) : '';
        if ($linkTable === '' || ($tagLabels === [] && !$this->linkSync->linkTableExists($linkTable))) {
            return [];
        }
        $this->linkSync->ensureModuleTagLinkTable($linkTable);

        $tagIds = [];
        foreach ($tagLabels as $label) {
            $tagRow = $this->createOrGetTag($moduleId, $label, $effectiveUserId, null, 'blue', $authCtx);
            $tid = (int) ($tagRow['id'] ?? 0);
            if ($tid > 0) {
                $tagIds[] = $tid;
            }
        }
        $tagIds = array_values(array_unique($tagIds));
        $this->linkSync->syncRecordTagIds($linkTable, $recordId, $tagIds, $effectiveUserId);

        return $tagIds;
    }

    /** @return list<array<string, mixed>> */
    public function getRecordTags(int $moduleId, int $recordId, ?PermissionContext $context = null): array
    {
        $this->accessPolicy->assertRecordAccess($context, $moduleId, $recordId, 'read');
        $linkTable = $this->linkSync->resolveModuleTagLinkTable($moduleId);
        if ($linkTable === '' || $recordId <= 0) {
            return [];
        }

        return $this->catalogRepository->fetchRecordLinkedTags($linkTable, $recordId);
    }

    /** @return array<string, mixed>|null */
    public function toggleBlock(int $groupId, int $valueId, ?PermissionContext $context = null): ?array
    {
        $this->accessPolicy->assertCatalogAccess($context, 'edit_catalog');
        $current = $this->findById($groupId, $valueId);
        if ($current === null) {
            return null;
        }
        $newAccess = ((int) ($current['special_access'] ?? 1)) === 1 ? 0 : 1;
        $this->linkSync->updateTagAcrossTiers(
            $groupId, $valueId,
            [
                'label' => (string) $current['label'], 'value' => (string) $current['value'],
                'color' => (string) ($current['color'] ?? 'blue'), 'special_access' => $newAccess,
            ],
            (string) $current['label'], (string) $current['value'], (int) ($current['module_id'] ?? 0)
        );
        $current['special_access'] = $newAccess;

        return $current;
    }

    /** @param array<string, mixed> $payload */
    public function updateValue(
        int $groupId, int $valueId, array $payload, ?PermissionContext $context = null,
    ): bool {
        $this->accessPolicy->assertCatalogAccess($context, 'edit_catalog');
        $current = $this->findById($groupId, $valueId);
        if ($current === null) {
            return false;
        }
        $label = trim((string) ($payload['label'] ?? $current['label']));
        $value = trim((string) ($payload['value'] ?? $label));
        $color = trim((string) ($payload['color'] ?? ($current['color'] ?? 'blue')));
        $specialAccess = isset($payload['special_access'])
            ? (int) $payload['special_access']
            : (int) ($current['special_access'] ?? 1);
        if (!in_array($specialAccess, self::ALLOWED_SPECIAL_ACCESS, true)) {
            throw new InvalidArgumentException('Invalid special_access lifecycle value for tag.');
        }
        $this->linkSync->updateTagAcrossTiers(
            $groupId, $valueId,
            [
                'label' => $label, 'value' => $value !== '' ? $value : $label,
                'color' => $color !== '' ? $color : 'blue', 'special_access' => $specialAccess,
            ],
            (string) $current['label'], (string) $current['value'], (int) ($current['module_id'] ?? 0)
        );

        return true;
    }

    public function deleteValue(int $groupId, int $valueId, ?PermissionContext $context = null): bool
    {
        $this->accessPolicy->assertCatalogAccess($context, 'delete_catalog');
        $current = $this->findById($groupId, $valueId);
        if ($current === null) {
            return false;
        }
        $this->linkSync->deleteTagAcrossTiers(
            $groupId, $valueId, (int) ($current['module_id'] ?? 0),
            (string) $current['label'], (string) $current['value']
        );

        return true;
    }

    public function ensureModuleTagGroup(
        int $moduleId, int $actorUserId = 1, ?PermissionContext $context = null,
    ): int {
        $modMeta = $this->accessPolicy->resolveModuleMetadata($moduleId);
        $authCtx = $this->accessPolicy->assertCatalogAccess($context, 'create_tag', $modMeta['name'] ?? null);

        return $this->ensureModuleTagGroupInternal($moduleId, $this->resolveEffectiveUserId($authCtx, $actorUserId));
    }

    private function resolveTargetModuleName(int $moduleId, ?int $groupId): ?string
    {
        if ($moduleId > 0) {
            return $this->accessPolicy->resolveModuleMetadata($moduleId)['name'] ?? null;
        }

        return $groupId !== null ? $this->accessPolicy->resolveGroupModuleName($groupId) : null;
    }

    private function resolveEffectiveUserId(PermissionContext $authCtx, int $actorUserId): int
    {
        if ($authCtx->actorUserId > 0) {
            return $authCtx->actorUserId;
        }

        return $actorUserId > 0 ? $actorUserId : 1;
    }

    /** @return array<string, mixed> */
    private function insertAndMirrorTag(
        int $targetGroupId, int $moduleId, string $label, string $color, int $userId,
    ): array {
        $safeColor = $color !== '' ? $color : 'blue';
        $shortVal = mb_substr($label, 0, 64);
        $shortLbl = mb_substr($label, 0, 128);
        $created = $this->catalogRepository->insertTagValue(
            $targetGroupId,
            $moduleId,
            $shortVal,
            $shortLbl,
            $safeColor,
            $userId
        );
        $this->linkSync->mirrorTagValueAcrossTiers($created);

        return $created;
    }

    private function ensureModuleTagGroupInternal(int $moduleId, int $actorUserId): int
    {
        $modMeta = $this->accessPolicy->resolveModuleMetadata($moduleId);
        $modName = $modMeta['name'] ?? "mod_{$moduleId}";
        $modLabel = $modMeta['label'] ?? "Module #{$moduleId}";
        $userId = $actorUserId > 0 ? $actorUserId : 1;

        return $this->catalogRepository->ensureModuleTagGroup($moduleId, $modName, $modLabel, $userId);
    }

    /** @return array<string, mixed>|null */
    private function findById(int $groupId, int $valueId): ?array
    {
        return $this->catalogRepository->findTagValueById($groupId, $valueId);
    }

    /** @return array<string, mixed>|null */
    private function findTagByLabel(int $groupId, int $moduleId, string $label): ?array
    {
        return $this->catalogRepository->findTagValueByLabel($groupId, $moduleId, $label);
    }
}
