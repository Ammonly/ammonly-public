<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Layout\Domain\Service\HeadScriptPluginNormalizer;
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
        . '`icon_class`, `params_json`, `sort_order`, `is_active`, `owner`, `co_owners`';

    private const string DEFAULT_WIDGET_COLS = '`id`, `widget_key`, `widget_type`, `title`, `show_title`, '
        . '`position_code`, `block_class`, `language_code`, `association_key`, `view_access`, `menu_assignment`, '
        . '`assigned_menu_ids`, `chrome`, `params_json`, `publish_up`, `publish_down`, `sort_order`, '
        . '`is_active`, `special_access`, `owner`, `co_owners`';
    private const string SQL_ORDER_SORT_ID = 'ORDER BY `sort_order` ASC, `id` ASC';

    private readonly string $tablePrefix;
    private readonly SqlStorefrontStructureIdentityQuery $structureIdentityQuery;

    /** @var array<string, list<array<string, mixed>>> */
    private array $widgetsByTableAndLang = [];

    public function __construct(
        private readonly PDO $pdo,
        string $tablePrefix = 's_'
    ) {
        $cleaned = preg_replace('/\W/', '', $tablePrefix) ?? 's_';
        $this->tablePrefix = $cleaned !== '' ? $cleaned : 's_';
        $this->structureIdentityQuery = new SqlStorefrontStructureIdentityQuery($this->pdo, $this->tablePrefix);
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
        string $widgetsTable = 's_core_layout_widgets'
    ): array {
        $normLang = strtolower(trim($languageCode));
        $cacheKey = $widgetsTable . ':' . $normLang;
        if (isset($this->widgetsByTableAndLang[$cacheKey])) {
            return $this->widgetsByTableAndLang[$cacheKey];
        }

        $safeTable = SqlIdentifierValidator::quote($widgetsTable);
        $colSql = $this->resolveSafeColumnsSql($widgetsTable, self::DEFAULT_WIDGET_COLS);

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
        string $widgetsTable = 's_core_layout_widgets'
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
    public function findHomeMenuItemRow(string $languageCode, string $menuTable = 's_core_menu_records'): ?array
    {
        $normLang = strtolower(trim($languageCode));
        $safeTable = SqlIdentifierValidator::quote($menuTable);
        $colSql = $this->resolveSafeColumnsSql($menuTable, self::MENU_SELECT_COLS);
        $accessSql = $this->resolveMenuAccessSql($menuTable);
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
        string $menuTable = 's_core_menu_records'
    ): ?array {
        $normLang = strtolower(trim($languageCode));
        $safeTable = SqlIdentifierValidator::quote($menuTable);
        $colSql = $this->resolveSafeColumnsSql($menuTable, self::MENU_SELECT_COLS);
        $accessSql = $this->resolveMenuAccessSql($menuTable);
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
        string $menuTable = 's_core_menu_records'
    ): array {
        $normLang = strtolower(trim($languageCode));
        $safeTable = SqlIdentifierValidator::quote($menuTable);
        $colSql = $this->resolveSafeColumnsSql($menuTable, self::MENU_SELECT_COLS);
        $accessSql = $this->resolveMenuAccessSql($menuTable);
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
    public function findActiveMenuItemRowById(int $id, string $menuTable = 's_core_menu_records'): ?array
    {
        $safeTable = SqlIdentifierValidator::quote($menuTable);
        $colSql = $this->resolveSafeColumnsSql($menuTable, self::MENU_SELECT_COLS);
        $accessSql = $this->resolveMenuAccessSql($menuTable);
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

    /**
     * Resolves an integration/system setting value from environment or tier-prefixed `core_settings_records`.
     * Returns empty string safely when unconfigured or unavailable (Zero Hardcoded External Domains Imperative).
     */
    public function resolveConfiguredSettingValue(string $settingKey, string $envKey = ''): string
    {
        $envVal = $envKey !== '' ? getenv($envKey) : false;
        if (is_string($envVal) && trim($envVal) !== '') {
            return trim($envVal);
        }

        $cleanKey = trim($settingKey);
        if ($cleanKey === '') {
            return '';
        }

        return $this->querySettingValue($cleanKey);
    }

    private function querySettingValue(string $cleanKey): string
    {
        $safeSettingsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_settings_records');

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `setting_value` FROM {$safeSettingsTable} "
                . 'WHERE `setting_key` = :key AND `special_access` = 1 LIMIT 1'
            );
            $stmt->execute([':key' => $cleanKey]);
            $val = $stmt->fetchColumn();
            return is_string($val) ? trim($val) : '';
        } catch (PDOException) {
            return '';
        }
    }

    /**
     * Fetches active storefront settings from `s_core_settings_records` as a flat key-value map.
     *
     * @return array<string, string>
     */
    public function fetchStorefrontSettingsMap(?string $settingsTable = null): array
    {
        $resolvedTable = $settingsTable !== null && trim($settingsTable) !== ''
            ? $settingsTable
            : $this->tablePrefix . 'core_settings_records';
        $safeTable = SqlIdentifierValidator::quote($resolvedTable);

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `setting_key`, `setting_value` FROM {$safeTable} WHERE `special_access` = 1"
            );
            $stmt->execute();
            /** @var list<array{setting_key?: mixed, setting_value?: mixed}> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $map = [];
            foreach ($rows as $row) {
                $key = is_string($row['setting_key'] ?? null) ? trim($row['setting_key']) : '';
                if ($key !== '') {
                    $map[$key] = is_scalar($row['setting_value'] ?? null)
                        ? trim((string) $row['setting_value'])
                        : '';
                }
            }

            return $map;
        } catch (PDOException $e) {
            error_log('[SqlStorefrontLayoutRepository] fetchStorefrontSettingsMap error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Resolves active 2-letter storefront language codes from `#17` (`s_core_language_records`),
     * returning `[]` when the table is not yet hydrated so callers fall back to `config/shop/defaults.php`.
     *
     * @return list<string>
     */
    public function fetchActiveLanguageCodes(?string $languageTable = null): array
    {
        $resolvedTable = $languageTable !== null && trim($languageTable) !== ''
            ? $languageTable
            : $this->tablePrefix . 'core_language_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $resolvedTable);
        if (!isset($cols['code'])) {
            return [];
        }
        $safeTable = SqlIdentifierValidator::quote($resolvedTable);
        $conditions = [];
        if (isset($cols['is_active'])) {
            $conditions[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $conditions[] = '`special_access` = 1';
        }
        $whereSql = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $orderParts = [];
        if (isset($cols['is_default'])) {
            $orderParts[] = '`is_default` DESC';
        }
        if (isset($cols['sort_order'])) {
            $orderParts[] = '`sort_order` ASC';
        }
        $orderParts[] = '`id` ASC';
        $orderSql = 'ORDER BY ' . implode(', ', $orderParts);

        try {
            $stmt = $this->pdo->query("SELECT `code` FROM {$safeTable} {$whereSql} {$orderSql}");
            $rawCodes = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];

            return $this->normalizeShortLocaleCodes($rawCodes);
        } catch (PDOException $e) {
            error_log('[SqlStorefrontLayoutRepository] fetchActiveLanguageCodes error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<int, mixed> $rawCodes
     * @return list<string>
     */
    private function normalizeShortLocaleCodes(array $rawCodes): array
    {
        $codes = [];
        foreach ($rawCodes as $raw) {
            $short = is_scalar($raw) ? strtolower(substr(trim((string) $raw), 0, 2)) : '';
            if (preg_match('/^[a-z]{2}$/', $short) === 1 && !in_array($short, $codes, true)) {
                $codes[] = $short;
            }
        }

        return $codes;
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
            static fn(string $col): bool => SqlIdentifierValidator::isValid($col)
        ));

        return $safeCols !== [] ? '`' . implode('`, `', $safeCols) . '`' : $fallbackCols;
    }
}
