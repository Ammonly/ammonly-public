<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Batch SQL metadata reader for `TierAiAtlasCompiler` (modules, fields, and menu breadcrumbs)
 * with zero N+1 queries.
 *
 * @package App\Core\Assistant\Infrastructure\Repository
 */
final readonly class SqlAiAtlasMetadataReader
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function isMysqlDriver(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public function connectionId(): int
    {
        return spl_object_id($this->pdo);
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveModules(string $prefix): array
    {
        $modTable = $prefix . 'core_module_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable);
        if (!isset($cols['name'])) {
            return [];
        }
        $wanted = ['id', 'type', 'name', 'label', 'route_url', 'table_name', 'table_alias'];
        $select = [];
        foreach ($wanted as $c) {
            if (isset($cols[$c])) {
                $select[] = SqlIdentifierValidator::quote($c);
            }
        }
        $quoted = SqlIdentifierValidator::quote($modTable);
        $activeCond = isset($cols['is_active']) ? 'WHERE `is_active` = 1 ' : '';
        $stmt = $this->pdo->query(
            sprintf('SELECT %s FROM %s %sORDER BY `id` ASC LIMIT 140', implode(', ', $select), $quoted, $activeCond)
        );

        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /** @return array<string, string> */
    public function fetchModuleRouteMap(string $prefix): array
    {
        $routes = [];
        foreach ($this->fetchActiveModules($prefix) as $row) {
            $name = strtolower(trim((string) ($row['name'] ?? '')));
            if ($name === '') {
                continue;
            }
            $rawRoute = trim((string) ($row['route_url'] ?? ''));
            $routes[$name] = '/' . ltrim($rawRoute !== '' ? $rawRoute : ('/' . $name), '/');
        }

        return $routes;
    }

    /**
     * @param list<int> $moduleIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function fetchFieldsBatch(string $prefix, array $moduleIds): array
    {
        $unique = array_values(array_unique(array_filter($moduleIds, static fn(int $id): bool => $id > 0)));
        $fldTable = $prefix . 'core_field_records';
        $cols = $unique !== [] ? SqlTableSchemaHelper::getTableColumns($this->pdo, $fldTable) : [];
        if (!isset($cols['field_key'], $cols['module_id'])) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($unique), '?'));
        $quoted = SqlIdentifierValidator::quote($fldTable);
        $orderCol = isset($cols['sort_order']) ? '`sort_order` ASC, `id` ASC' : '`id` ASC';
        $filterOrder = isset($cols['is_filterable']) ? '`is_filterable` DESC, ' . $orderCol : $orderCol;
        $stmt = $this->pdo->prepare(
            "SELECT `module_id`, `field_key`, `uitype_id` FROM {$quoted} "
            . "WHERE `module_id` IN ({$placeholders}) ORDER BY {$filterOrder}"
        );
        $stmt->execute($unique);

        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(int) $row['module_id']][] = $row;
        }

        return $grouped;
    }

    /** @return array<string, string> */
    public function fetchMenuPathsByModule(string $prefix): array
    {
        $menuTable = $prefix . 'core_menu_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $menuTable);
        $urlCol = '';
        if (isset($cols['route_url'])) {
            $urlCol = 'route_url';
        } elseif (isset($cols['url'])) {
            $urlCol = 'url';
        }
        if (!isset($cols['label']) || $urlCol === '') {
            return [];
        }

        $quotedUrlCol = SqlIdentifierValidator::quote($urlCol);
        $select = ['`id`', '`label`', "{$quotedUrlCol} AS `route_url`"];
        if (isset($cols['parent_id'])) {
            $select[] = '`parent_id`';
        }
        if (isset($cols['module_name'])) {
            $select[] = '`module_name`';
        }
        $conds = [];
        if (isset($cols['is_active'])) {
            $conds[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $conds[] = '`special_access` = 1';
        }
        $quoted = SqlIdentifierValidator::quote($menuTable);
        $where = $conds !== [] ? 'WHERE ' . implode(' AND ', $conds) . ' ' : '';
        $stmt = $this->pdo->query(
            sprintf('SELECT %s FROM %s %sORDER BY `id` ASC LIMIT 250', implode(', ', $select), $quoted, $where)
        );
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return $this->buildMenuMapFromRows($rows);
    }

    /** @return list<array{id: int, name: string, label: string}> */
    public function fetchEditablePicklists(string $prefix): array
    {
        $pkTable = $prefix . 'core_picklist_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $pkTable);
        if (!isset($cols['id'], $cols['name'], $cols['label'])) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($pkTable);
        $where = isset($cols['is_system']) ? 'WHERE `is_system` = 0 ' : '';
        $stmt = $this->pdo->query(
            "SELECT `id`, `name`, `label` FROM {$quoted} {$where}ORDER BY `id` ASC LIMIT 80"
        );
        if ($stmt === false) {
            return [];
        }

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'id'    => (int) ($r['id'] ?? 0),
                'name'  => trim((string) ($r['name'] ?? '')),
                'label' => trim((string) ($r['label'] ?? '')),
            ];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, string>
     */
    private function buildMenuMapFromRows(array $rows): array
    {
        $labelsById = [];
        foreach ($rows as $r) {
            $labelsById[(int) ($r['id'] ?? 0)] = trim((string) ($r['label'] ?? ''));
        }

        $map = [];
        foreach ($rows as $r) {
            $mod = $this->resolveMenuModuleKey($r);
            if ($mod !== '' && !isset($map[$mod])) {
                $map[$mod] = $this->formatMenuBreadcrumb($r, $mod, $labelsById);
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $labelsById
     */
    private function formatMenuBreadcrumb(array $row, string $mod, array $labelsById): string
    {
        $url = trim((string) ($row['route_url'] ?? $row['url'] ?? ''));
        $parentId = (int) ($row['parent_id'] ?? 0);
        $parentLbl = $parentId > 0 ? ($labelsById[$parentId] ?? '') : '';
        $lbl = trim((string) ($row['label'] ?? $mod));
        $crumb = $parentLbl !== '' ? "{$parentLbl} > {$lbl}" : $lbl;

        return $url !== '' ? "{$crumb} ({$url})" : $crumb;
    }

    /** @param array<string, mixed> $row */
    private function resolveMenuModuleKey(array $row): string
    {
        $mod = strtolower(trim((string) ($row['module_name'] ?? '')));
        if ($mod !== '') {
            return $mod;
        }
        $url = trim((string) ($row['route_url'] ?? $row['url'] ?? ''));
        if ($url === '' || $url === '#') {
            return '';
        }

        return strtolower(str_replace(['/', '-'], '_', trim($url, '/')));
    }
}
