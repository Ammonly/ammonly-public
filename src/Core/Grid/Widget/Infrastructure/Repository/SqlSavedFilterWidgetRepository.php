<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * SQL repository executing read-only saved filter metadata lookups, chart aggregations,
 * and batch user display-name resolution for `FilterMiniListWidget` and `FilterChartWidget`.
 *
 * @package App\Core\Grid\Widget\Infrastructure\Repository
 */
final readonly class SqlSavedFilterWidgetRepository
{
    /** @var list<string> */
    private const array FILTER_COLUMNS = [
        'id', 'module_id', 'name', 'label', 'icon_class', 'visible_fields',
        'default_sort', 'default_order', 'per_page', 'is_default', 'is_system',
        'status', 'scope', 'conditions', 'special_access', 'created_by',
        'owner', 'shared_with',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    public function getDriverName(): string
    {
        return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchFilterRowById(string $prefix, int $filterId): ?array
    {
        $tableName = $prefix . 'core_filter_records';
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $selectSql = $this->buildFilterSelectList($tableName);
        try {
            $stmt = $this->pdo->prepare("SELECT {$selectSql} FROM {$safeTable} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $filterId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlSavedFilterWidgetRepository] fetchFilterRowById failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchFilterRowByName(string $prefix, int $moduleId, string $filterName): ?array
    {
        $tableName = $prefix . 'core_filter_records';
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $selectSql = $this->buildFilterSelectList($tableName);
        try {
            $stmt = $this->pdo->prepare(
                "SELECT {$selectSql} FROM {$safeTable} WHERE `module_id` = :module_id AND `name` = :name LIMIT 1"
            );
            $stmt->execute([':module_id' => $moduleId, ':name' => $filterName]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlSavedFilterWidgetRepository] fetchFilterRowByName failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @param array<string, mixed> $queryParams
     * @return list<array<string, mixed>>
     */
    public function fetchAggregationRows(string $sql, array $queryParams): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($queryParams);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param list<string> $rawLabels
     * @return list<string>
     */
    public function resolveUserDisplayLabels(string $prefix, array $rawLabels): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn(string $v): int => ctype_digit($v) ? (int) $v : 0, $rawLabels),
            static fn(int $id): bool => $id > 0,
        )));
        if ($ids === []) {
            return $rawLabels;
        }

        $safeUsersTable = SqlIdentifierValidator::quote($prefix . 'mod_users_records');
        $placeholders = [];
        $bindings = [];
        foreach ($ids as $idx => $id) {
            $ph = ':uid_' . $idx;
            $placeholders[] = $ph;
            $bindings[$ph] = $id;
        }

        try {
            $sql = 'SELECT `id`, `first_name`, `last_name`, `username` '
                . "FROM {$safeUsersTable} WHERE `id` IN (" . implode(', ', $placeholders) . ')';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            $map = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $uRow) {
                $map[(string) $uRow['id']] = $this->formatUserRowLabel($uRow);
            }

            return array_map(static fn(string $raw): string => $map[$raw] ?? $raw, $rawLabels);
        } catch (PDOException $e) {
            error_log('[SqlSavedFilterWidgetRepository] resolveUserDisplayLabels failed: ' . $e->getMessage());
            return $rawLabels;
        }
    }

    /**
     * @param array<string, mixed> $uRow
     */
    private function formatUserRowLabel(array $uRow): string
    {
        $fullName = trim(((string) ($uRow['first_name'] ?? '')) . ' ' . ((string) ($uRow['last_name'] ?? '')));
        if ($fullName !== '') {
            return $fullName;
        }
        $username = trim((string) ($uRow['username'] ?? ''));

        return $username !== '' ? $username : '#' . $uRow['id'];
    }

    private function buildFilterSelectList(string $tableName): string
    {
        $existing = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $cols = $existing !== []
            ? array_values(array_filter(self::FILTER_COLUMNS, static fn(string $c): bool => isset($existing[$c])))
            : ['id', 'module_id', 'name', 'label', 'visible_fields', 'scope', 'conditions', 'special_access', 'owner'];
        $effective = $cols !== [] ? $cols : ['id', 'module_id', 'name', 'label', 'visible_fields'];
        $exprs = array_map([SqlIdentifierValidator::class, 'quote'], $effective);
        if ($existing !== []) {
            $safeTable = SqlIdentifierValidator::quote($tableName);
            $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $tableName, $safeTable);
            if ($coExpr !== null) {
                $exprs[] = $coExpr;
            } elseif (isset($existing[CoOwnerSnapshotColumn::COLUMN])) {
                $exprs[] = SqlIdentifierValidator::quote(CoOwnerSnapshotColumn::COLUMN);
            }
        }

        return implode(', ', $exprs);
    }
}
