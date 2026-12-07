<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * SQL repository for Hybrid Adjacency List + Nested Set tree operations and relational lifecycle helpers.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlNestedSetTreeRepository
{
    private const string SQL_AND = ' AND ';

    private string $tablePrefix;

    public function __construct(private PDO $pdo, ?string $tablePrefix = null)
    {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!TierRegistry::isValidPrefix((string) ($prefix))) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Expected one of p_, h_, c_, s_.', $prefix)
            );
        }
        $this->tablePrefix = $prefix;
    }

    public function sanitizeIdentifier(string $identifier): string
    {
        if (preg_match('/^\w+$/', $identifier) !== 1) {
            throw new InvalidArgumentException("Invalid SQL identifier: {$identifier}");
        }

        return $identifier;
    }

    public function hasColumn(string $tableName, string $columnName): bool
    {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $safeCol = $this->sanitizeIdentifier($columnName);

        return SqlTableSchemaHelper::hasColumn($this->pdo, $safeTable, $safeCol);
    }

    /**
     * Resolves an existing slug/label column for materialized path generation without failing on missing columns.
     */
    public function resolveAvailableSlugColumn(string $tableName, string $preferred = 'slug'): string
    {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $safePreferred = $this->sanitizeIdentifier($preferred);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $safeTable);
        if ($cols === []) {
            return $safePreferred;
        }

        $candidates = array_unique([$safePreferred, 'route_url', 'slug', 'label', 'title', 'name', 'path']);
        foreach ($candidates as $candidate) {
            if (isset($cols[$candidate])) {
                return $candidate;
            }
        }

        return isset($cols['id']) ? 'id' : $safePreferred;
    }

    /**
     * @return list<int>
     */
    public function fetchDistinctTierIds(string $tableName): array
    {
        $safeTable = $this->sanitizeIdentifier($tableName);
        if (!$this->hasColumn($safeTable, 'target_tier_id')) {
            return [];
        }

        $sql = "SELECT DISTINCT `target_tier_id` FROM `{$safeTable}` "
            . 'WHERE `target_tier_id` IS NOT NULL ORDER BY `target_tier_id` ASC';
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return [];
        }

        /** @var list<int|string> $raw */
        $raw = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_filter(
            array_map(static fn(int|string $v): int => (int) $v, $raw),
            static fn(int $v): bool => $v > 0
        ));
    }

    /**
     * @param array<string, mixed> $scope
     * @return list<array<string, mixed>>
     */
    public function fetchScopedRows(string $tableName, array $scope = [], string $slugColumn = 'slug'): array
    {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $effectiveSlug = $this->resolveAvailableSlugColumn($safeTable, $slugColumn);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $safeTable);

        $selectCols = ['id', 'parent_id', 'level', 'lft', 'rgt', 'sort_order', 'path'];
        if (!in_array($effectiveSlug, $selectCols, true)) {
            $selectCols[] = $effectiveSlug;
        }
        foreach (['route_url', 'slug', 'label', 'title'] as $fallbackCol) {
            if ($cols !== [] && isset($cols[$fallbackCol]) && !in_array($fallbackCol, $selectCols, true)) {
                $selectCols[] = $fallbackCol;
            }
        }
        if ($cols !== []) {
            $selectCols = array_values(array_filter($selectCols, static fn(string $c): bool => isset($cols[$c])));
        }

        $quotedCols = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $selectCols));
        [$whereSql, $params] = $this->buildScopeWhere($scope, $cols);
        $whereClause = $whereSql !== '' ? ' WHERE ' . $whereSql : '';
        $orderCol = ($cols === [] || isset($cols['sort_order'])) ? '`sort_order` ASC, `id` ASC' : '`id` ASC';

        $stmt = $this->pdo->prepare("SELECT {$quotedCols} FROM `{$safeTable}`{$whereClause} ORDER BY {$orderCol}");
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<array{id:int,parent_id:int|null,level:int,lft:int,rgt:int,sort_order:int,path:string}> $computed
     */
    public function persistCoordinates(string $tableName, array $computed, bool $preserveSortOrder = false): void
    {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $sortSql = $preserveSortOrder ? '' : '`sort_order` = :sort_order, ';
            $sql = "UPDATE `{$safeTable}` SET `parent_id` = :parent_id, `level` = :level, "
                . "`lft` = :lft, `rgt` = :rgt, {$sortSql}`path` = :path WHERE `id` = :id";
            $stmt = $this->pdo->prepare($sql);
            foreach ($computed as $n) {
                $params = [
                    ':parent_id' => $n['parent_id'], ':level' => $n['level'],
                    ':lft' => $n['lft'], ':rgt' => $n['rgt'], ':path' => $n['path'], ':id' => $n['id'],
                ];
                if (!$preserveSortOrder) {
                    $params[':sort_order'] = $n['sort_order'];
                }
                $stmt->execute($params);
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (PDOException $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param list<int> $orderedIds
     */
    public function updateSiblingOrder(string $tableName, ?int $parentId, array $orderedIds): void
    {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $sql = "UPDATE `{$safeTable}` SET `parent_id` = :pid, `sort_order` = :ord WHERE `id` = :id";
        $stmt = $this->pdo->prepare($sql);
        foreach ($orderedIds as $idx => $id) {
            $stmt->execute([':pid' => $parentId, ':ord' => $idx + 1, ':id' => $id]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchNodeRow(string $tableName, int $nodeId): ?array
    {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $extra = $this->hasColumn($safeTable, 'target_tier_id') ? ', `target_tier_id`' : '';
        $stmt = $this->pdo->prepare("SELECT `id`, `lft`, `rgt`{$extra} FROM `{$safeTable}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $nodeId]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $scope
     * @return list<int>
     */
    public function fetchSubtreeIds(string $tableName, int $lft, int $rgt, array $scope = []): array
    {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $safeTable);
        [$whereSql, $params] = $this->buildScopeWhere($scope, $cols);
        $params[':lft'] = $lft;
        $params[':rgt'] = $rgt;
        $andScope = $whereSql !== '' ? self::SQL_AND . $whereSql : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$safeTable}` WHERE `lft` BETWEEN :lft AND :rgt{$andScope} ORDER BY `lft` ASC"
        );
        $stmt->execute($params);
        /** @var list<int|string> $rawIds */
        $rawIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn(int|string $id): int => (int) $id, $rawIds);
    }

    /**
     * @param array<string, mixed> $scope
     * @param list<string>         $columns
     * @return list<array<string, mixed>>
     */
    public function fetchBreadcrumbRows(
        string $tableName,
        int $lft,
        int $rgt,
        array $scope = [],
        array $columns = ['id', 'parent_id', 'level', 'lft', 'rgt', 'sort_order', 'path', 'slug']
    ): array {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $safeTable);
        $validColumns = [];
        foreach ($columns as $col) {
            $safeCol = $this->sanitizeIdentifier($col);
            if ($tableCols === [] || isset($tableCols[$safeCol])) {
                $validColumns[] = "`{$safeCol}`";
            }
        }
        if ($validColumns === []) {
            $validColumns = ['`id`'];
        }
        [$whereSql, $params] = $this->buildScopeWhere($scope, $tableCols);
        $params[':lft'] = $lft;
        $params[':rgt'] = $rgt;
        $andScope = $whereSql !== '' ? self::SQL_AND . $whereSql : '';
        $safeCols = implode(', ', $validColumns);
        $sql = "SELECT {$safeCols} FROM `{$safeTable}` "
            . "WHERE `lft` <= :lft AND `rgt` >= :rgt{$andScope} ORDER BY `lft` ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function copyPicklistValues(int $sourceId, int $targetId, int $actorId): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_picklist_value_records');
        $cols = '`picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`, '
            . '`is_default`, `is_editable`, `is_active`, `is_pending_delete`, `created_at`, `updated_at`, '
            . '`created_by`, `owner`';
        $sql = "INSERT INTO {$table} ({$cols}) SELECT :target_id, `value`, `short_code`, "
            . '`label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_editable`, `is_active`, 0, '
            . 'CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, :created_by, :owner '
            . "FROM {$table} WHERE `picklist_id` = :source_id AND `is_pending_delete` = 0";
        $this->pdo->prepare($sql)->execute([
            ':target_id'  => $targetId,
            ':source_id'  => $sourceId,
            ':created_by' => $actorId,
            ':owner'      => $actorId,
        ]);
    }

    public function syncContactOrganizationRelations(int $contactId, ?string $module, int $relatedId): void
    {
        $pivotMap = BootstrapModuleCatalogConfig::getContactOrgPivotMap();
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            foreach ($pivotMap as $spec) {
                $tbl = SqlIdentifierValidator::quote($spec['table']);
                $this->pdo->prepare("DELETE FROM {$tbl} WHERE `contact_id` = :cid")
                    ->execute([':cid' => $contactId]);
            }
            if ($module !== null && $relatedId > 0 && isset($pivotMap[$module])) {
                $table = SqlIdentifierValidator::quote($pivotMap[$module]['table']);
                $col = SqlIdentifierValidator::quote($pivotMap[$module]['fk']);
                $sql = "INSERT INTO {$table} ({$col}, `contact_id`) VALUES (:rel_id, :contact_id)";
                $this->pdo->prepare($sql)->execute([':rel_id' => $relatedId, ':contact_id' => $contactId]);
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (\Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Resolves a unique snake_case code key against `$tableName.$column` when creating records. */
    public function resolveUniqueCodeSlug(string $tableName, string $column, string $source): string
    {
        $base = ModuleMetadata::slugifyCodeKey($source, 58);
        if ($tableName === '') {
            return $base;
        }
        $resolved = $base;
        $fallback = $base . '_' . substr(bin2hex(random_bytes(3)), 0, 5);
        try {
            $qTable = SqlIdentifierValidator::quote($tableName);
            $qCol = SqlIdentifierValidator::quote($column);
            $stmt = $this->pdo->prepare("SELECT 1 FROM {$qTable} WHERE {$qCol} = :v LIMIT 1");
            $foundFree = false;
            for ($n = 1; $n <= 50 && !$foundFree; $n++) {
                $candidate = $n === 1 ? $base : "{$base}_{$n}";
                $stmt->execute([':v' => $candidate]);
                if ($stmt->fetchColumn() === false) {
                    $resolved = $candidate;
                    $foundFree = true;
                }
            }
            if (!$foundFree) {
                $resolved = $fallback;
            }
        } catch (\Exception) {
            $resolved = $base;
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $tableCols
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildScopeWhere(array $scope, array $tableCols = []): array
    {
        $clauses = [];
        $params = [];
        foreach ($scope as $col => $val) {
            $safeCol = $this->sanitizeIdentifier($col);
            if ($tableCols !== [] && !isset($tableCols[$safeCol])) {
                continue;
            }
            if ($val === null) {
                $clauses[] = "`{$safeCol}` IS NULL";
            } else {
                $paramKey = ':scope_' . $safeCol;
                $clauses[] = "`{$safeCol}` = {$paramKey}";
                $params[$paramKey] = $val;
            }
        }

        return [implode(self::SQL_AND, $clauses), $params];
    }
}
