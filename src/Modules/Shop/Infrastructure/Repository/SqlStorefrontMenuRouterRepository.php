<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * SQL repository for storefront menu routing and navigation tree queries (`s_core_menu_records`).
 *
 * @package App\Modules\Shop\Infrastructure\Repository
 */
final class SqlStorefrontMenuRouterRepository
{
    private const string SELECT_COLS = '`id`, `parent_id`, `level`, `lft`, `rgt`, `path`, `target_tier_id`, '
        . '`menu_location`, `language_code`, `association_key`, `is_home`, `view_access`, `sort_mode`, '
        . '`module_name`, `type`, `target_type`, `target_entity_id`, `template_id`, `storefront_theme_id`, '
        . '`sidebar_position`, `page_heading`, `show_page_heading`, `page_heading_tag`, `show_in_menu`, '
        . '`open_in_new_tab`, `meta_title`, `meta_description`, `meta_robots`, `label`, `route_url`, '
        . '`icon_class`, `params_json`, `sort_order`, `is_active`, `owner`';

    /** @var array<string, list<array<string, mixed>>> */
    private array $activeRowsByTableAndLang = [];
    private readonly string $menuTable;

    public function __construct(
        private readonly PDO $pdo,
        ?string $menuTable = null
    ) {
        $this->menuTable = ($menuTable !== null && trim($menuTable) !== '')
            ? trim($menuTable)
            : AppTier::shop()->coreTable('menu_records');
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findHomeMenuRow(string $languageCode, ?string $menuTable = null): ?array
    {
        $normLang = strtolower(trim($languageCode));
        $rows = $this->loadActiveMenuRows($normLang, $menuTable);
        $fallback = null;
        foreach ($rows as $row) {
            if ((int) ($row['is_home'] ?? 0) !== 1) {
                continue;
            }
            if (strtolower(trim((string) ($row['language_code'] ?? '*'))) === $normLang) {
                return $row;
            }
            $fallback ??= $row;
        }

        return $fallback;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByPathOrUrl(
        string $cleanUrl,
        string $shopUrl,
        string $cleanPath,
        string $languageCode,
        ?string $menuTable = null
    ): ?array {
        $normLang = strtolower(trim($languageCode));
        $rows = $this->loadActiveMenuRows($normLang, $menuTable);
        $bestRow = null;
        $bestRank = 0;
        foreach ($rows as $row) {
            $routeUrl = (string) ($row['route_url'] ?? '');
            $rowPath = (string) ($row['path'] ?? '');
            if ($routeUrl !== $cleanUrl && $routeUrl !== $shopUrl && $rowPath !== $cleanPath) {
                continue;
            }
            $rank = $this->rankMatchedMenuRow($row, $normLang);
            if ($rank > $bestRank) {
                $bestRow = $row;
                $bestRank = $rank;
                if ($bestRank === 6) {
                    break;
                }
            }
        }

        return $bestRow;
    }

    /**
     * Ranks candidate menu rows so routable `type = view` / `menu_alias` items always win
     * over footer or shortcut `custom_url` links sharing the same URL.
     *
     * @param array<string, mixed> $row
     */
    private function rankMatchedMenuRow(array $row, string $normLang): int
    {
        $isExactLang = strtolower(trim((string) ($row['language_code'] ?? '*'))) === $normLang;
        $type = strtolower(trim((string) ($row['type'] ?? 'view')));
        $targetType = strtolower(trim((string) ($row['target_type'] ?? '')));
        $nonRoutableTypes = ['custom_url', 'external_url', 'separator', 'divider', 'heading', 'link'];
        $isRoutable = !in_array($type, $nonRoutableTypes, true)
            && $targetType !== ''
            && !in_array($targetType, $nonRoutableTypes, true);
        if (!$isRoutable) {
            return $isExactLang ? 2 : 1;
        }
        $isFooter = str_contains(strtolower((string) ($row['menu_location'] ?? '')), 'footer');
        if ($isExactLang) {
            return $isFooter ? 5 : 6;
        }

        return $isFooter ? 3 : 4;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findActiveRowsByLocation(
        string $menuLocation,
        string $languageCode,
        ?string $menuTable = null
    ): array {
        $normLang = strtolower(trim($languageCode));
        $targetLoc = trim($menuLocation);

        return array_values(array_filter(
            $this->loadActiveMenuRows($normLang, $menuTable),
            static fn(array $row): bool => (string) ($row['menu_location'] ?? '') === $targetLoc
        ));
    }

    /**
     * @param list<string> $targetTypes
     * @return list<array<string, mixed>>
     */
    public function findActiveRowsByTargetTypes(
        array $targetTypes,
        string $languageCode,
        ?string $menuTable = null
    ): array {
        $normLang = strtolower(trim($languageCode));

        return array_values(array_filter(
            $this->loadActiveMenuRows($normLang, $menuTable),
            static fn(array $row): bool => in_array(
                strtolower(trim((string) ($row['target_type'] ?? ''))),
                $targetTypes,
                true
            )
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadActiveMenuRows(string $normLang, ?string $menuTable = null): array
    {
        $resolvedTable = $this->resolveTableName($menuTable);
        $safeTable = $this->quoteTable($resolvedTable);
        if ($safeTable === null) {
            return [];
        }

        $cacheKey = $resolvedTable . ':' . $normLang . ':' . $this->pdo->lastInsertId();
        if (!isset($this->activeRowsByTableAndLang[$cacheKey])) {
            $colSql = $this->resolveMenuColumnsSql($resolvedTable);
            $saClause = $this->resolveSpecialAccessClause($resolvedTable);
            $isWildcardLookup = $normLang === '' || $normLang === '*';
            $langClause = $isWildcardLookup ? '' : " AND `language_code` IN (:lang, '*')";
            $sql = "SELECT {$colSql} FROM {$safeTable} "
                . "WHERE `is_active` = 1{$saClause}{$langClause} "
                . 'ORDER BY `sort_order` ASC, `id` ASC';
            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($isWildcardLookup ? [] : [':lang' => $normLang]);
                /** @var list<array<string, mixed>> $rows */
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $this->activeRowsByTableAndLang[$cacheKey] = $rows;
            } catch (PDOException $e) {
                error_log('[SqlStorefrontMenuRouterRepository] loadActiveMenuRows error: ' . $e->getMessage());
                return [];
            }
        }

        return $this->activeRowsByTableAndLang[$cacheKey];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findCachedActiveRowById(int $id, string $languageCode, ?string $menuTable = null): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $normLang = strtolower(trim($languageCode));
        foreach ($this->loadActiveMenuRows($normLang, $menuTable) as $row) {
            if ((int) ($row['id'] ?? 0) === $id) {
                return $row;
            }
        }

        return $this->findRowById($id, $menuTable);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findActiveRowsByAssociationKey(string $associationKey, ?string $menuTable = null): array
    {
        $cleanAssoc = trim($associationKey);
        if ($cleanAssoc === '') {
            return [];
        }

        return array_values(array_filter(
            $this->loadActiveMenuRows('*', $menuTable),
            static fn(array $row): bool => trim((string) ($row['association_key'] ?? '')) === $cleanAssoc
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findRowById(int $id, ?string $menuTable = null): ?array
    {
        $resolvedTable = $this->resolveTableName($menuTable);
        $safeTable = $this->quoteTable($resolvedTable);
        if ($safeTable === null || $id <= 0) {
            return null;
        }

        $colSql = $this->resolveMenuColumnsSql($resolvedTable);
        $saClause = $this->resolveSpecialAccessClause($resolvedTable);
        try {
            $stmt = $this->pdo->prepare(
                "SELECT {$colSql} FROM {$safeTable} WHERE `id` = :id AND `is_active` = 1{$saClause} LIMIT 1"
            );
            $stmt->execute([':id' => $id]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlStorefrontMenuRouterRepository] findRowById error: ' . $e->getMessage());
            return null;
        }
    }

    private function resolveSpecialAccessClause(string $menuTable): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $menuTable);

        return ($cols === [] || isset($cols['special_access'])) ? ' AND `special_access` = 1' : '';
    }

    private function resolveTableName(?string $overrideTable): string
    {
        return $overrideTable !== null && trim($overrideTable) !== '' ? trim($overrideTable) : $this->menuTable;
    }

    private function quoteTable(string $table): ?string
    {
        try {
            return SqlIdentifierValidator::quote($table);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function resolveMenuColumnsSql(string $menuTable): string
    {
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $menuTable));
        $safeCols = array_values(array_filter(
            $cols,
            static fn(string $col): bool => $col !== 'co_owners' && SqlIdentifierValidator::isValid($col)
        ));
        $base = $safeCols !== [] ? '`' . implode('`, `', $safeCols) . '`' : self::SELECT_COLS;
        $coSelect = SqlIdentifierValidator::isValid($menuTable)
            ? (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
                ->selectOrNull($this->pdo, $menuTable, SqlIdentifierValidator::quote($menuTable))
            : 'NULL AS `co_owners`';

        return $base . ', ' . $coSelect;
    }
}
