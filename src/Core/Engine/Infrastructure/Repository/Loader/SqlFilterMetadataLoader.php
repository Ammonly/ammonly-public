<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository\Loader;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Query\Clause\Filter\RecordsTableCoOwnerPredicate;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\FilterUserColumnsRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlFilterUserColumnsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordView\Application\Service\ModuleViewDefaultsCacheService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * SQL Filter and Grid Filter Metadata Loader with strict private/shared filter IDOR
 * and `special_access = 1` fail-closed guards.
 */
final readonly class SqlFilterMetadataLoader
{
    private const string FILTER_TABLE = 'core_filter_records';

    private string $tablePrefix;
    private ?FilterUserColumnsRepositoryInterface $userColumnsRepo;
    private ?PermissionGuard $guard;

    public function __construct(
        private PDO $pdo,
        ?FilterUserColumnsRepositoryInterface $userColumnsRepo = null,
        ?string $tablePrefix = null,
        ?PermissionGuard $guard = null,
    ) {
        $this->userColumnsRepo = $userColumnsRepo;
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->guard = $guard;
    }

    public function findFilter(
        int $moduleId,
        ?int $filterId,
        MetadataRepositoryInterface $metadataRepo,
        ?int $userId = null
    ): FilterMetadata {
        $filter = null;
        if ($filterId !== null) {
            $row = $this->fetchFilterRow($moduleId, $filterId);
            if ($row !== null && $this->isFilterRowAccessible($row, $userId)) {
                $filter = FilterMetadata::fromRow($row);
            }
        }

        if ($filter === null) {
            $row = $this->fetchFilterRow($moduleId, null);
            if ($row !== null && $this->isFilterRowAccessible($row, $userId)) {
                $filter = FilterMetadata::fromRow($row);
            }
        }

        if ($filter === null) {
            $filter = $this->buildFallbackFilter($moduleId, $metadataRepo);
        }

        return $this->applyUserOverrides($this->applyModuleDefaults($filter, $moduleId, $metadataRepo), $userId);
    }

    /** @return array<int, FilterMetadata> */
    public function findModuleFilters(
        int $moduleId, PermissionContext $context, MetadataRepositoryInterface $metadataRepo,
    ): array {
        $filterTable = $this->tablePrefix . self::FILTER_TABLE;
        SqlIdentifierValidator::assertIdentifier($filterTable);
        $safeTable = SqlIdentifierValidator::quote($filterTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $filterTable);
        $selectCols = $this->buildSelectColumnsSql($filterTable, $safeTable, $cols);

        $canViewAll = $this->canViewAllFilters($context);
        [$sql, $params] = $canViewAll
            ? $this->buildAllFiltersQuery($safeTable, $selectCols, $moduleId)
            : $this->buildScopedFiltersQuery($safeTable, $selectCols, $cols, $moduleId, $context);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = array_values(array_filter(
            $rows,
            fn(array $r): bool => (!isset($r['special_access']) || (int) $r['special_access'] === 1)
                && ($canViewAll || $this->isFilterRowAccessible($r, $context->actorUserId))
        ));

        if ($rows === []) {
            return [$this->buildFallbackFilter($moduleId, $metadataRepo)];
        }

        $filters = array_map(
            fn(array $r): FilterMetadata => $this->applyModuleDefaults(
                FilterMetadata::fromRow($r), $moduleId, $metadataRepo
            ),
            $rows
        );
        if ($this->userColumnsRepo !== null && $context->actorUserId > 0) {
            $filters = array_map(
                fn(FilterMetadata $flt): FilterMetadata => $this->applyUserOverrides($flt, $context->actorUserId),
                $filters
            );
        }

        return $filters;
    }

    private function applyModuleDefaults(
        FilterMetadata $flt, int $moduleId, MetadataRepositoryInterface $repo,
    ): FilterMetadata {
        if (!$flt->isDefault && !$flt->isSystem) {
            return $flt;
        }
        try {
            $modName = $repo->findModuleById($moduleId)->name;
        } catch (Exception $e) {
            error_log('[SqlFilterMetadataLoader::applyModuleDefaults] ' . $e->getMessage());
            return $flt;
        }
        $dg = ModuleViewDefaultsCacheService::getDatagridDefaults($this->pdo, $this->tablePrefix, $modName);

        return $dg !== [] ? $flt->withUserState($dg, false) : $flt;
    }

    public function clearCache(): void
    {
        if ($this->userColumnsRepo instanceof SqlFilterUserColumnsRepository) {
            $this->userColumnsRepo->clearCache();
        }
    }

    public function ensureDefaultModuleFilterId(
        int $moduleId,
        MetadataRepositoryInterface $metadataRepo,
        int $actorUserId = 1,
    ): int {
        $existing = $this->fetchFilterRow($moduleId, null);
        if ($existing !== null && isset($existing['id']) && (int) $existing['id'] > 0) {
            return (int) $existing['id'];
        }
        $filterTable = $this->tablePrefix . self::FILTER_TABLE;
        SqlIdentifierValidator::assertIdentifier($filterTable);
        $safeTable = SqlIdentifierValidator::quote($filterTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $filterTable);

        $anySql = "SELECT `id` FROM {$safeTable} WHERE `module_id` = :m"
            . (($cols === [] || isset($cols['special_access'])) ? ' AND `special_access` = 1' : '')
            . (($cols === [] || isset($cols['scope'])) ? " AND `scope` = 'public'" : '')
            . ' ORDER BY `id` ASC LIMIT 1';
        $anyStmt = $this->pdo->prepare($anySql);
        $anyStmt->execute([':m' => $moduleId]);
        $anyId = $anyStmt->fetchColumn();
        if ($anyId !== false && (int) $anyId > 0) {
            return (int) $anyId;
        }

        $fallback = $this->buildFallbackFilter($moduleId, $metadataRepo);
        $safeActor = max(1, $actorUserId);
        $insStmt = $this->pdo->prepare(
            "INSERT INTO {$safeTable} (`module_id`, `name`, `label`, `icon_class`, `visible_fields`, "
            . '`default_sort`, `default_order`, `per_page`, `is_default`, `is_system`, `status`, `scope`, '
            . '`conditions`, `special_access`, `created_by`, `owner`, `is_shared`) VALUES '
            . "(:m, :n, 'All', 'bi bi-list-ul', :vf, 'id', 'DESC', 15, 1, 1, 'active', 'public', '[]', 1, :u, :o, 1)"
        );
        $insStmt->execute([
            ':m' => $moduleId,
            ':n' => 'all_default_' . $moduleId,
            ':vf' => (string) json_encode($fallback->visibleFields, JSON_UNESCAPED_UNICODE),
            ':u' => $safeActor,
            ':o' => $safeActor,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function canViewAllFilters(PermissionContext $context): bool
    {
        return $this->guard !== null && $this->guard->canView($context, 'all_filters', 'engine');
    }

    /**
     * @return array{0: string, 1: array<string, int>}
     */
    private function buildAllFiltersQuery(string $safeTable, string $selectCols, int $moduleId): array
    {
        $sql = "SELECT {$selectCols} FROM {$safeTable} "
            . 'WHERE `module_id` = :module_id AND `special_access` = 1 '
            . 'ORDER BY `is_default` DESC, `is_system` DESC, `label` ASC';

        return [$sql, [':module_id' => $moduleId]];
    }

    /**
     * @param array<string, mixed> $cols
     * @return array{0: string, 1: array<string, int|string>}
     */
    private function buildScopedFiltersQuery(
        string $safeTable,
        string $selectCols,
        array $cols,
        int $moduleId,
        PermissionContext $context
    ): array {
        $params = [':module_id' => $moduleId];
        $ownerSql = $this->buildOwnerMatchSql($cols, $context->actorUserId, $params);
        $coOwnerSql = (new RecordsTableCoOwnerPredicate($this->pdo))->build(
            $this->tablePrefix . self::FILTER_TABLE,
            $safeTable . '.`id`',
            'flt_co',
            $context->actorUserId,
            $params
        );
        $sharedSql = $coOwnerSql !== null ? "OR (`scope` = 'shared' AND {$coOwnerSql}) " : '';

        $sql = "SELECT {$selectCols} FROM {$safeTable} "
            . 'WHERE `module_id` = :module_id AND `special_access` = 1 AND ('
            . "`scope` = 'public' OR `is_system` = 1 "
            . "OR (`scope` IN ('private', 'shared') AND {$ownerSql}) "
            . $sharedSql . ') '
            . 'ORDER BY `is_default` DESC, `is_system` DESC, `label` ASC';

        return [$sql, $params];
    }

    private function isFilterCoOwner(int $filterId, int $userId): bool
    {
        $params = [':flt_id' => $filterId];
        $existsSql = (new RecordsTableCoOwnerPredicate($this->pdo))
            ->build($this->tablePrefix . self::FILTER_TABLE, ':flt_id', 'flt_co', $userId, $params);
        if ($existsSql === null || $filterId <= 0) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT ' . $existsSql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * @param array<string, mixed>      $cols
     * @param array<string, int|string> $params
     */
    private function buildOwnerMatchSql(array $cols, int $actorUserId, array &$params): string
    {
        $hasOwner = isset($cols['owner']);
        $hasCreatedBy = isset($cols['created_by']);
        if ($hasOwner && $hasCreatedBy) {
            $params[':actor_owner_id'] = $actorUserId;
            $params[':actor_created_id'] = $actorUserId;
            return '(`owner` = :actor_owner_id OR (`owner` IS NULL AND `created_by` = :actor_created_id))';
        }
        if ($hasCreatedBy) {
            $params[':actor_created_id'] = $actorUserId;
            return '`created_by` = :actor_created_id';
        }
        $params[':actor_owner_id'] = $actorUserId;

        return '`owner` = :actor_owner_id';
    }

    /** @param array<string, mixed> $row */
    private function isFilterRowAccessible(array $row, ?int $userId): bool
    {
        if (isset($row['special_access']) && (int) $row['special_access'] !== 1) {
            return false;
        }
        $scope = strtolower(trim((string) ($row['scope'] ?? 'public')));
        if (!empty($row['is_system']) || $scope === 'public') {
            return true;
        }

        return $userId !== null && $userId > 0 && match ($scope) {
            'private' => $this->resolveFilterOwnerId($row) === $userId,
            'shared'  => $this->resolveFilterOwnerId($row) === $userId
                || $this->isFilterCoOwner((int) ($row['id'] ?? 0), $userId),
            default   => false,
        };
    }

    /** @param array<string, mixed> $row */
    private function resolveFilterOwnerId(array $row): int
    {
        foreach (['owner', 'created_by'] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && (int) $row[$key] > 0) {
                return (int) $row[$key];
            }
        }

        return 0;
    }

    private function applyUserOverrides(FilterMetadata $filter, ?int $userId): FilterMetadata
    {
        if ($this->userColumnsRepo === null || $userId === null || $userId <= 0 || $filter->id <= 0) {
            return $filter;
        }

        $userState = $this->userColumnsRepo->findUserFilterState($filter->id, $userId);
        if ($userState !== null) {
            return $filter->withUserState($userState);
        }

        $userCols = $this->userColumnsRepo->findUserColumns($filter->id, $userId);
        $userLetter = $this->userColumnsRepo->findUserLetterField($filter->id, $userId);
        $hasCols = $userCols !== null && $userCols !== [];
        $effectiveCols = $hasCols ? $userCols : $filter->visibleFields;

        return ($hasCols || $userLetter !== null)
            ? $filter->withVisibleFields($effectiveCols, true, $userLetter)
            : $filter;
    }

    /** @return array<string, mixed>|null */
    private function fetchFilterRow(int $moduleId, ?int $filterId): ?array
    {
        $filterTable = $this->tablePrefix . self::FILTER_TABLE;
        SqlIdentifierValidator::assertIdentifier($filterTable);
        $safeTable = SqlIdentifierValidator::quote($filterTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $filterTable);
        $selectCols = $this->buildSelectColumnsSql($filterTable, $safeTable, $cols);
        $saSql = ($cols === [] || isset($cols['special_access'])) ? ' AND `special_access` = 1' : '';

        $isSpecific = $filterId !== null;
        $whereSql = '`module_id` = :module_id'
            . ($isSpecific ? ' AND `id` = :id' : ' AND `is_default` = 1')
            . $saSql;
        $params = $isSpecific
            ? [':id' => $filterId, ':module_id' => $moduleId]
            : [':module_id' => $moduleId];

        $sql = "SELECT {$selectCols} FROM {$safeTable} WHERE {$whereSql} LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /** @param array<string, mixed> $cols */
    private function buildSelectColumnsSql(string $filterTable, string $safeTable, array $cols): string
    {
        $desired = [
            'id', 'module_id', 'name', 'label', 'icon_class', 'visible_fields',
            'default_sort', 'default_order', 'per_page', 'is_default',
            'is_system', 'scope', 'special_access', 'created_by', 'owner', 'conditions',
        ];
        $selected = $cols === []
            ? $desired
            : array_values(array_filter($desired, static fn(string $c): bool => isset($cols[$c])));
        $exprs = array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $selected);
        $exprs[] = $cols !== []
            ? (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $filterTable, $safeTable)
            : 'NULL AS `co_owners`';

        return implode(', ', $exprs);
    }

    private function buildFallbackFilter(int $moduleId, MetadataRepositoryInterface $metadataRepo): FilterMetadata
    {
        $fields = $metadataRepo->findFields($moduleId);
        $keys = array_map(
            static fn(FieldMetadata $f): string => $f->fieldKey,
            array_filter($fields, static fn(FieldMetadata $f): bool => !$f->isSystem)
        );

        return new FilterMetadata(
            id: 0,
            moduleId: $moduleId,
            name: 'fallback',
            label: 'All',
            visibleFields: array_values($keys),
            defaultSort: 'id',
            defaultOrder: 'DESC',
            perPage: 15,
            isDefault: true,
            isSystem: true,
            scope: 'public',
        );
    }
}
