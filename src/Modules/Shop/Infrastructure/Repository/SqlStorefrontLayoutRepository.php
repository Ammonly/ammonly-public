<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Layout\Domain\Service\HeadScriptPluginNormalizer;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * SQL Repository for Storefront Layout Widgets (`s_core_layout_widgets`)
 * and Storefront Menu Router records (`s_core_menu_records`).
 *
 * @package App\Modules\Shop\Infrastructure\Repository
 */
final class SqlStorefrontLayoutRepository
{
    private const string MENU_SELECT_COLS = '`id`, `parent_id`, `level`, `lft`, `rgt`, `path`, `target_tier_id`, '
        . '`menu_location`, `language_code`, `association_key`, `is_home`, `view_access`, `sort_mode`, '
        . '`module_name`, `type`, `target_type`, `target_entity_id`, `template_id`, `sidebar_position`, '
        . '`page_heading`, `show_page_heading`, `page_heading_tag`, `show_in_menu`, `open_in_new_tab`, '
        . '`meta_title`, `meta_description`, `meta_robots`, `label`, `route_url`, '
        . '`icon_class`, `params_json`, `sort_order`, `is_active`, `owner`';

    private const string DEFAULT_WIDGET_COLS = '`id`, `widget_key`, `widget_type`, `title`, `show_title`, '
        . '`position_code`, `block_class`, `language_code`, `association_key`, `view_access`, `menu_assignment`, '
        . '`assigned_menu_ids`, `chrome`, `params_json`, `publish_up`, `publish_down`, `sort_order`, '
        . '`is_active`, `special_access`, `owner`';
    private const string SQL_ORDER_SORT_ID = 'ORDER BY `sort_order` ASC, `id` ASC';

    private readonly string $tablePrefix;
    private readonly SqlStorefrontStructureIdentityQuery $structureIdentityQuery;
    private readonly SqlStorefrontSettingsAndLocaleQuery $settingsAndLocaleQuery;

    /** @var array<string, list<array<string, mixed>>> */
    private array $widgetsByTableAndLang = [];

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $defaultPrefix = AppTier::shop()->prefix();
        $cleaned = preg_replace('/\W/', '', $tablePrefix ?? $defaultPrefix) ?? $defaultPrefix;
        $this->tablePrefix = $cleaned !== '' ? $cleaned : $defaultPrefix;
        $this->structureIdentityQuery = new SqlStorefrontStructureIdentityQuery($this->pdo, $this->tablePrefix);
        $this->settingsAndLocaleQuery = new SqlStorefrontSettingsAndLocaleQuery($this->pdo, $this->tablePrefix);
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchActiveWidgetsByLanguage(
        string $languageCode,
        ?string $widgetsTable = null
    ): array {
        $resolvedWidgetsTable = $this->resolveWidgetsTable($widgetsTable);
        $normLang = strtolower(trim($languageCode));
        $cacheKey = $resolvedWidgetsTable . ':' . $normLang;
        if (isset($this->widgetsByTableAndLang[$cacheKey])) {
            return $this->widgetsByTableAndLang[$cacheKey];
        }

        $safeTable = SqlIdentifierValidator::quote($resolvedWidgetsTable);
        $colSql = $this->resolveSafeColumnsSql($resolvedWidgetsTable, self::DEFAULT_WIDGET_COLS);

        $sql = "SELECT {$colSql} FROM {$safeTable} "
            . "WHERE `special_access` = 1 AND `language_code` IN (:lang, '*') "
            . self::SQL_ORDER_SORT_ID;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':lang' => $normLang]);
            /** @var list<array<string, mixed>> $rawRows */
            $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $rows = array_map(HeadScriptPluginNormalizer::normalizePluginRow(...), $rawRows);
            $this->widgetsByTableAndLang[$cacheKey] = $rows;

            return $rows;
        } catch (PDOException $e) {
            error_log('[SqlStorefrontLayoutRepository] fetchActiveWidgetsByLanguage error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetches active widgets strictly for a single requested layout position (`position_code`).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchActiveWidgetsByPositionAndLanguage(
        string $positionCode,
        string $languageCode,
        ?string $widgetsTable = null
    ): array {
        $cleanPos = trim($positionCode);
        if ($cleanPos === '') {
            return [];
        }

        return array_values(array_filter(
            $this->fetchActiveWidgetsByLanguage($languageCode, $widgetsTable),
            static fn(array $row): bool => (string) ($row['position_code'] ?? '') === $cleanPos
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findHomeMenuItemRow(string $languageCode, ?string $menuTable = null): ?array
    {
        $resolvedMenuTable = $this->resolveMenuTable($menuTable);
        $normLang = strtolower(trim($languageCode));
        $safeTable = SqlIdentifierValidator::quote($resolvedMenuTable);
        $colSql = $this->resolveSafeColumnsSql($resolvedMenuTable, self::MENU_SELECT_COLS);
        $accessSql = $this->resolveMenuAccessSql($resolvedMenuTable);
        $sql = "SELECT {$colSql} FROM {$safeTable} "
            . "WHERE `is_active` = 1{$accessSql} AND `is_home` = 1 AND `language_code` IN (:lang, '*') "
            . 'ORDER BY CASE WHEN `language_code` = :lang_exact THEN 0 ELSE 1 END ASC, `sort_order` ASC LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':lang' => $normLang, ':lang_exact' => $normLang]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlStorefrontLayoutRepository] findHomeMenuItemRow error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findMenuItemRowByPathOrUrl(
        string $cleanUrl,
        string $shopUrl,
        string $cleanPath,
        string $languageCode,
        ?string $menuTable = null
    ): ?array {
        $resolvedMenuTable = $this->resolveMenuTable($menuTable);
        $normLang = strtolower(trim($languageCode));
        $safeTable = SqlIdentifierValidator::quote($resolvedMenuTable);
        $colSql = $this->resolveSafeColumnsSql($resolvedMenuTable, self::MENU_SELECT_COLS);
        $accessSql = $this->resolveMenuAccessSql($resolvedMenuTable);
        $sql = "SELECT {$colSql} FROM {$safeTable} "
            . "WHERE `is_active` = 1{$accessSql} AND (`route_url` IN (:url, :shop_url) OR `path` = :path) "
            . "AND `language_code` IN (:lang, '*') "
            . 'ORDER BY CASE WHEN `language_code` = :lang_exact THEN 0 ELSE 1 END ASC, `sort_order` ASC LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':url'        => $cleanUrl,
                ':shop_url'   => $shopUrl,
                ':path'       => $cleanPath,
                ':lang'       => $normLang,
                ':lang_exact' => $normLang,
            ]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlStorefrontLayoutRepository] findMenuItemRowByPathOrUrl error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchNavigationRows(
        string $menuLocation,
        string $languageCode,
        ?string $menuTable = null
    ): array {
        $resolvedMenuTable = $this->resolveMenuTable($menuTable);
        $normLang = strtolower(trim($languageCode));
        $safeTable = SqlIdentifierValidator::quote($resolvedMenuTable);
        $colSql = $this->resolveSafeColumnsSql($resolvedMenuTable, self::MENU_SELECT_COLS);
        $accessSql = $this->resolveMenuAccessSql($resolvedMenuTable);
        $sql = "SELECT {$colSql} FROM {$safeTable} "
            . "WHERE `is_active` = 1{$accessSql} AND `menu_location` = :loc AND `language_code` IN (:lang, '*') "
            . self::SQL_ORDER_SORT_ID;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':loc' => trim($menuLocation), ':lang' => $normLang]);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlStorefrontLayoutRepository] fetchNavigationRows error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveMenuItemRowById(int $id, ?string $menuTable = null): ?array
    {
        $resolvedMenuTable = $this->resolveMenuTable($menuTable);
        $safeTable = SqlIdentifierValidator::quote($resolvedMenuTable);
        $colSql = $this->resolveSafeColumnsSql($resolvedMenuTable, self::MENU_SELECT_COLS);
        $accessSql = $this->resolveMenuAccessSql($resolvedMenuTable);
        $stmt = $this->pdo->prepare(
            "SELECT {$colSql} FROM {$safeTable} WHERE `id` = :id AND `is_active` = 1{$accessSql} LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function resolveMenuAccessSql(string $menuTable): string
    {
        $menuCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $menuTable);

        return isset($menuCols['special_access']) ? ' AND `special_access` = 1' : '';
    }

    public function resolveConfiguredSettingValue(string $settingKey, string $envKey = ''): string
    {
        return $this->settingsAndLocaleQuery->resolveConfiguredSettingValue($settingKey, $envKey);
    }

    /**
     * @return array<string, string>
     */
    public function fetchStorefrontSettingsMap(?string $settingsTable = null): array
    {
        return $this->settingsAndLocaleQuery->fetchStorefrontSettingsMap($settingsTable);
    }

    /**
     * @return list<string>
     */
    public function fetchActiveLanguageCodes(?string $languageTable = null): array
    {
        return $this->settingsAndLocaleQuery->fetchActiveLanguageCodes($languageTable);
    }

    private function resolveWidgetsTable(?string $widgetsTable): string
    {
        return ($widgetsTable !== null && trim($widgetsTable) !== '')
            ? trim($widgetsTable)
            : $this->tablePrefix . 'core_layout_widgets';
    }

    private function resolveMenuTable(?string $menuTable): string
    {
        return ($menuTable !== null && trim($menuTable) !== '')
            ? trim($menuTable)
            : $this->tablePrefix . 'core_menu_records';
    }

    /**
     * Fetches the active organizational structure node supplying storefront identity & logo.
     *
     * @return array<string, mixed>|null
     */
    public function fetchStorefrontIdentityStructureRow(?string $structureTable = null): ?array
    {
        return $this->structureIdentityQuery->fetch($structureTable);
    }

    private function resolveSafeColumnsSql(string $table, string $fallbackCols): string
    {
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
        $safeCols = array_values(array_filter(
            $cols,
            static fn(string $col): bool => $col !== 'co_owners' && SqlIdentifierValidator::isValid($col)
        ));
        $base = $safeCols !== [] ? '`' . implode('`, `', $safeCols) . '`' : $fallbackCols;
        $coSelect = SqlIdentifierValidator::isValid($table)
            ? (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
                ->selectOrNull($this->pdo, $table, SqlIdentifierValidator::quote($table))
            : 'NULL AS `co_owners`';

        return $base . ', ' . $coSelect;
    }
}
