<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\TagsTransformer;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;
use PDOException;

/** Manages the system tag catalog, inline user tag creation, blocking governance, and per-module tag link tables. */
final readonly class TagCatalogService
{
    private const string SELECT_TAG_COLS = 'SELECT `id`, `tag_group_id`, `module_id`, `value`, `label`, `color`, '
        . '`sort_order`, `special_access`, `created_by`, `created_at`, `updated_at`';
    private const array ALLOWED_SPECIAL_ACCESS = [0, 1, 2, 3];

    private string $tablePrefix;
    private TagsTransformer $transformer;
    private TagLinkSynchronizer $linkSync;
    private TagCatalogServiceAccessPolicy $accessPolicy;

    public function __construct(
        private PDO $pdo, ?string $tablePrefix = null, ?TagsTransformer $transformer = null,
        ?TagLinkSynchronizer $linkSync = null, ?PermissionGuard $permissionGuard = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!TierRegistry::isValidPrefix((string) ($resolvedPrefix))) {
            throw new InvalidArgumentException('Invalid table prefix for tag catalog service.');
        }
        $this->tablePrefix = $resolvedPrefix;
        $this->transformer = $transformer ?? new TagsTransformer();
        $this->linkSync = $linkSync ?? new TagLinkSynchronizer($this->pdo, $this->tablePrefix, $this->transformer);
        $this->accessPolicy = new TagCatalogServiceAccessPolicy($this->pdo, $this->tablePrefix, $permissionGuard);
    }

    /** @return list<array<string, mixed>> */
    public function listByGroupId(int $groupId, ?PermissionContext $context = null): array
    {
        $groupModName = $this->accessPolicy->resolveGroupModuleName($groupId);
        $this->accessPolicy->assertCatalogAccess($context, 'read_group', $groupModName);

        $valTable = SqlIdentifierValidator::quote("{$this->tablePrefix}core_tag_value_records");
        $stmt = $this->pdo->prepare(
            self::SELECT_TAG_COLS
            . " FROM {$valTable} WHERE `tag_group_id` = :gid ORDER BY `sort_order` ASC, `id` ASC"
        );
        $stmt->execute([':gid' => $groupId]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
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

        $valTable = SqlIdentifierValidator::quote("{$this->tablePrefix}core_tag_value_records");
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `tag_group_id`, `module_id`, `value`, `label`, `color`, `special_access` '
                . "FROM {$valTable} WHERE `module_id` = :mid AND `special_access` = 1 "
                . 'ORDER BY `sort_order` ASC, `label` ASC'
            );
            $stmt->execute([':mid' => $moduleId]);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[TagCatalogService] listActiveByModuleId failed: ' . $e->getMessage());

            return [];
        }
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
        $quotedLink = SqlIdentifierValidator::quote($linkTable);
        $valTable = SqlIdentifierValidator::quote("{$this->tablePrefix}core_tag_value_records");
        try {
            $stmt = $this->pdo->prepare(
                'SELECT tv.`id`, tv.`value`, tv.`label`, tv.`color`, tv.`special_access` '
                . "FROM {$quotedLink} rt INNER JOIN {$valTable} tv ON tv.`id` = rt.`tag_id` "
                . 'WHERE rt.`record_id` = :rid ORDER BY rt.`id` ASC'
            );
            $stmt->execute([':rid' => $recordId]);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[TagCatalogService] getRecordTags failed: ' . $e->getMessage());

            return [];
        }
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
        $valTable = SqlIdentifierValidator::quote("{$this->tablePrefix}core_tag_value_records");
        $nextSort = $this->fetchNextSortOrder($targetGroupId);
        $safeColor = $color !== '' ? $color : 'blue';
        $shortVal = mb_substr($label, 0, 64);
        $shortLbl = mb_substr($label, 0, 128);

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$valTable} (`tag_group_id`, `module_id`, `value`, `label`, `color`, "
            . '`sort_order`, `special_access`, `created_by`, `owner`) '
            . 'VALUES (:gid, :mid, :val, :lbl, :clr, :sort, 1, :uid, :owner)'
        );
        $stmt->execute([
            ':gid' => $targetGroupId, ':mid' => $moduleId, ':val' => $shortVal, ':lbl' => $shortLbl,
            ':clr' => $safeColor, ':sort' => $nextSort, ':uid' => $userId, ':owner' => $userId,
        ]);

        $created = [
            'id' => (int) $this->pdo->lastInsertId(), 'tag_group_id' => $targetGroupId, 'module_id' => $moduleId,
            'value' => $shortVal, 'label' => $shortLbl, 'color' => $safeColor, 'sort_order' => $nextSort,
            'special_access' => 1, 'created_by' => $userId, 'created_at' => date('Y-m-d H:i:s'),
        ];
        $this->linkSync->mirrorTagValueAcrossTiers($created);

        return $created;
    }

    private function ensureModuleTagGroupInternal(int $moduleId, int $actorUserId): int
    {
        $tagTable = SqlIdentifierValidator::quote("{$this->tablePrefix}core_tag_records");
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$tagTable} WHERE `module_id` = :mid ORDER BY `id` ASC LIMIT 1"
        );
        $stmt->execute([':mid' => $moduleId]);
        $existingId = $stmt->fetchColumn();
        if ($existingId !== false && (int) $existingId > 0) {
            return (int) $existingId;
        }
        $modMeta = $this->accessPolicy->resolveModuleMetadata($moduleId);
        $modName = $modMeta['name'] ?? "mod_{$moduleId}";
        $modLabel = $modMeta['label'] ?? "Module #{$moduleId}";
        $userId = $actorUserId > 0 ? $actorUserId : 1;

        $ins = $this->pdo->prepare(
            "INSERT INTO {$tagTable} (`module_id`, `name`, `label`, `description`, "
            . '`is_system`, `status`, `special_access`, `created_by`, `owner`) '
            . "VALUES (:mid, :name, :lbl, :desc, 1, 'active', 1, :uid, :owner)"
        );
        $ins->execute([
            ':mid' => $moduleId, ':name' => mb_substr("{$modName}_tags", 0, 64),
            ':lbl' => mb_substr("Tags ({$modLabel})", 0, 128), ':desc' => "User tags catalog for {$modLabel}",
            ':uid' => $userId, ':owner' => $userId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    private function findById(int $groupId, int $valueId): ?array
    {
        $valTable = SqlIdentifierValidator::quote("{$this->tablePrefix}core_tag_value_records");
        $stmt = $this->pdo->prepare(
            self::SELECT_TAG_COLS . " FROM {$valTable} WHERE `id` = :id AND `tag_group_id` = :gid LIMIT 1"
        );
        $stmt->execute([':id' => $valueId, ':gid' => $groupId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function findTagByLabel(int $groupId, int $moduleId, string $label): ?array
    {
        $valTable = SqlIdentifierValidator::quote("{$this->tablePrefix}core_tag_value_records");
        $stmt = $this->pdo->prepare(
            self::SELECT_TAG_COLS . " FROM {$valTable} WHERE (`tag_group_id` = :gid OR `module_id` = :mid) "
            . 'AND (LOWER(`label`) = LOWER(:lbl) OR LOWER(`value`) = LOWER(:val)) LIMIT 1'
        );
        $stmt->execute([':gid' => $groupId, ':mid' => $moduleId, ':lbl' => $label, ':val' => $label]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function fetchNextSortOrder(int $groupId): int
    {
        $valTable = SqlIdentifierValidator::quote("{$this->tablePrefix}core_tag_value_records");
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(`sort_order`), 0) + 10 FROM {$valTable} WHERE `tag_group_id` = :gid"
        );
        $stmt->execute([':gid' => $groupId]);

        return (int) $stmt->fetchColumn();
    }
}
