<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Builds schema-aware column lists and cross-driver (`MySQL`/`SQLite`) upsert SQL
 * for replicating `p_core_menu_records` into tier menu tables (`h_`, `c_`, `s_`).
 */
final readonly class SqlMenuTierSyncBuilder
{
    /** @var list<string> */
    public const array ALL_MENU_COLUMNS = [
        'id', 'parent_id', 'level', 'lft', 'rgt', 'path', 'target_tier_id', 'menu_location',
        'language_code', 'association_key', 'is_home', 'view_access', 'sort_mode', 'module_name',
        'name', 'type', 'target_type', 'target_entity_id', 'template_id', 'storefront_theme_id',
        'sidebar_position',
        'page_heading', 'show_page_heading', 'page_heading_tag', 'show_in_menu', 'open_in_new_tab',
        'meta_title', 'meta_description', 'meta_robots', 'label', 'route_url', 'icon_class',
        'params_json', 'sort_order', 'is_active', 'status', 'description', 'special_access',
        'created_at', 'updated_at', 'created_by', 'owner', 'co_owners',
    ];

    /** @var array<int, string> */
    public const array TIER_TABLES = [
        2 => 'h_core_menu_records',
        3 => 'c_core_menu_records',
        4 => 's_core_menu_records',
    ];

    public static function resolveTierMenuTable(int $tierId): ?string
    {
        $tier = AppTier::tryFromTierId($tierId);

        return ($tier !== null && !$tier->isPanel()) ? $tier->menuTable() : (self::TIER_TABLES[$tierId] ?? null);
    }

    /**
     * Builds schema-aware INSERT or UPDATE SQL & parameter map for `p_core_menu_records`
     * (handling optional `storefront_theme_id` and `params_json` columns across SQLite/MariaDB).
     *
     * @param array<string, mixed> $fields
     * @return array{sql: string, params: array<string, mixed>}
     */
    public static function prepareMutationSql(
        PDO $pdo,
        string $tableName,
        array $fields,
        ?int $updateId = null,
    ): array {
        $tableCols = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        $optionalCols = ['storefront_theme_id', 'params_json'];
        $extraInsertCols = '';
        $extraInsertVals = '';
        $extraUpdateSet = '';

        foreach ($optionalCols as $optCol) {
            $paramKey = ':' . $optCol;
            if (!isset($tableCols[$optCol])) {
                unset($fields[$paramKey]);
                continue;
            }
            if (!array_key_exists($paramKey, $fields)) {
                $fields[$paramKey] = null;
            }
            $extraInsertCols .= "`{$optCol}`, ";
            $extraInsertVals .= "{$paramKey}, ";
            $extraUpdateSet .= "`{$optCol}` = {$paramKey}, ";
        }

        $qTable = SqlIdentifierValidator::quote($tableName);
        if ($updateId === null) {
            $sql = "INSERT INTO {$qTable} ("
                . '`parent_id`, `target_tier_id`, `menu_location`, `language_code`, `association_key`, `is_home`, '
                . '`view_access`, `sort_mode`, `module_name`, `name`, `type`, `target_type`, `target_entity_id`, '
                . "`template_id`, {$extraInsertCols}`sidebar_position`, `page_heading`, `show_page_heading`, "
                . '`page_heading_tag`, `show_in_menu`, `open_in_new_tab`, `meta_title`, `meta_description`, '
                . '`meta_robots`, `label`, `route_url`, `icon_class`, `sort_order`, `is_active`, `special_access`, '
                . '`created_by`, `owner`) VALUES ('
                . ':parent_id, :target_tier_id, :menu_location, :language_code, :association_key, :is_home, '
                . ':view_access, :sort_mode, :module_name, :name, :type, :target_type, :target_entity_id, '
                . ":template_id, {$extraInsertVals}:sidebar_position, :page_heading, :show_page_heading, "
                . ':page_heading_tag, :show_in_menu, :open_in_new_tab, :meta_title, :meta_description, '
                . ':meta_robots, :label, :route_url, :icon_class, :sort_order, :is_active, :special_access, '
                . ':created_by, :owner)';

            return ['sql' => $sql, 'params' => $fields];
        }

        $sql = "UPDATE {$qTable} SET "
            . '`parent_id` = :parent_id, `target_tier_id` = :target_tier_id, `menu_location` = :menu_location, '
            . '`language_code` = :language_code, `association_key` = :association_key, `is_home` = :is_home, '
            . '`view_access` = :view_access, `sort_mode` = :sort_mode, `module_name` = :module_name, '
            . '`name` = :name, `type` = :type, `target_type` = :target_type, `target_entity_id` = :target_entity_id, '
            . "`template_id` = :template_id, {$extraUpdateSet}`sidebar_position` = :sidebar_position, "
            . '`page_heading` = :page_heading, `show_page_heading` = :show_page_heading, '
            . '`page_heading_tag` = :page_heading_tag, `show_in_menu` = :show_in_menu, '
            . '`open_in_new_tab` = :open_in_new_tab, `meta_title` = :meta_title, '
            . '`meta_description` = :meta_description, `meta_robots` = :meta_robots, '
            . '`label` = :label, `route_url` = :route_url, `icon_class` = :icon_class, '
            . '`sort_order` = :sort_order, `is_active` = :is_active, `special_access` = :special_access, '
            . '`updated_at` = CURRENT_TIMESTAMP WHERE `id` = :id';

        return ['sql' => $sql, 'params' => array_merge($fields, [':id' => $updateId])];
    }

    public static function buildSelectColumnsSql(PDO $pdo, string $tableName): string
    {
        $tableCols = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        $cols = $tableCols === []
            ? self::ALL_MENU_COLUMNS
            : array_values(array_filter(self::ALL_MENU_COLUMNS, static fn(string $c): bool => isset($tableCols[$c])));

        return implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols !== [] ? $cols : ['id']));
    }

    /** @return list<string> */
    public static function resolveSyncColumns(PDO $pdo, string $srcTable, string $tierTable): array
    {
        $srcCols = SqlTableSchemaHelper::getTableColumns($pdo, $srcTable);
        $dstCols = SqlTableSchemaHelper::getTableColumns($pdo, $tierTable);
        if ($srcCols === [] && $dstCols === []) {
            return self::ALL_MENU_COLUMNS;
        }

        return $dstCols === [] ? [] : array_values(array_filter(
            self::ALL_MENU_COLUMNS,
            static fn(string $c): bool => ($srcCols === [] || isset($srcCols[$c])) && isset($dstCols[$c])
        ));
    }

    /** @param list<string> $cols */
    public static function buildUpsertSyncSql(PDO $pdo, string $srcTable, string $tierTable, array $cols): string
    {
        $quotedTierTable = SqlIdentifierValidator::quote($tierTable);
        $quotedSrcTable = SqlIdentifierValidator::quote($srcTable);
        $quotedCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
        $isSqlite = self::isSqliteDriver($pdo);
        $hasBounds = in_array('lft', $cols, true) && in_array('rgt', $cols, true);
        $assignments = [];
        foreach ($cols as $col) {
            if (!in_array($col, ['id', 'created_at', 'created_by'], true)) {
                $assignments[] = self::buildColumnUpsertAssignment($quotedTierTable, $col, $isSqlite, $hasBounds);
            }
        }
        $activeSql = in_array('special_access', $cols, true) ? ' AND `special_access` != 3' : '';
        $conflictSql = $isSqlite ? 'ON CONFLICT(`id`) DO UPDATE SET' : 'ON DUPLICATE KEY UPDATE';

        return "INSERT INTO {$quotedTierTable} ({$quotedCols}) SELECT {$quotedCols} FROM {$quotedSrcTable} "
            . "WHERE `target_tier_id` = :tier_id{$activeSql} {$conflictSql} " . implode(', ', $assignments);
    }

    private static function buildColumnUpsertAssignment(
        string $quotedTierTable,
        string $col,
        bool $isSqlite,
        bool $hasBounds
    ): string {
        $qCol = SqlIdentifierValidator::quote($col);
        $newRef = static fn(string $c): string => $isSqlite
            ? 'excluded.' . SqlIdentifierValidator::quote($c)
            : 'VALUES(' . SqlIdentifierValidator::quote($c) . ')';
        $curRef = "{$quotedTierTable}.{$qCol}";
        $ifExpr = static fn(string $cond, string $t, string $f): string => $isSqlite
            ? "CASE WHEN {$cond} THEN {$t} ELSE {$f} END"
            : "IF({$cond}, {$t}, {$f})";

        return match (true) {
            $col === 'owner' =>
                "{$qCol} = " . $ifExpr("{$newRef($col)} != 1", $newRef($col), $curRef),
            $col === 'co_owners' || $col === 'path' =>
                "{$qCol} = COALESCE({$newRef($col)}, {$curRef})",
            $hasBounds && in_array($col, ['level', 'lft', 'rgt'], true) =>
                "{$qCol} = " . $ifExpr("{$newRef('rgt')} > {$newRef('lft')}", $newRef($col), $curRef),
            default => "{$qCol} = {$newRef($col)}",
        };
    }

    private static function isSqliteDriver(PDO $pdo): bool
    {
        try {
            return (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        } catch (Exception $e) {
            error_log('SqlMenuTierSyncBuilder driver detection error: ' . $e->getMessage());

            return false;
        }
    }

    /** @return list<array<string, mixed>> */
    public static function fetchRemoteTemplatesCatalog(int $targetTierId): array
    {
        $resolvedTier = AppTier::tryFromTierId($targetTierId);
        $slug = $resolvedTier !== null ? $resolvedTier->value : 'panel';
        $inst = \App\Core\Engine\Application\Service\SystemLevelResolver::resolveCrossTierInstance($slug);
        if ($inst === null) {
            return [];
        }
        try {
            $gw = new \App\Core\Instance\Application\Service\RemoteInstanceEngineGateway(
                new \App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient()
            );
            $res = $gw->fetchList($inst, 'view_templates', new \App\Core\Grid\GridRequest(1, 200));
            $list = is_array($res['data']['records'] ?? null) ? $res['data']['records'] : [];
            $unwrap = static fn(mixed $v): mixed => is_array($v) && array_key_exists('raw', $v) ? $v['raw'] : $v;
            return array_values(array_map(static fn(array $r): array => [
                'id' => (int) $unwrap($r['id'] ?? 0), 'name' => (string) $unwrap($r['name'] ?? ''),
                'template_key' => (string) $unwrap($r['code'] ?? ''),
                'target_type' => (string) $unwrap($r['view_type'] ?? ''),
                'layout_mode' => (string) $unwrap($r['layout_mode'] ?? ''),
            ], array_filter($list, 'is_array')));
        } catch (Exception $e) {
            error_log('SqlMenuTierSyncBuilder remote templates error: ' . $e->getMessage());
            return [];
        }
    }
}
