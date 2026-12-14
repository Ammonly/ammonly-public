<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Layout\Domain\Contract\LayoutRepositoryInterface;
use App\Core\Layout\Domain\Service\HeadScriptPluginNormalizer;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * SQL persistence implementation of LayoutRepositoryInterface.
 *
 * Queries core layout position assignments and unified UI/CMS plugin records using explicit column lists.
 *
 * @package App\Core\Layout\Infrastructure\Repository
 */
final class SqlLayoutRepository implements LayoutRepositoryInterface
{
    private const array ALLOWED_WIDGET_COLUMNS = [
        'id',
        'widget_key',
        'owner_module_id',
        'plugin_type',
        'widget_type',
        'title',
        'show_title',
        'module_tag',
        'heading_tag',
        'header_class',
        'position_code',
        'theme_name',
        'display_variant',
        'chrome',
        'css_classes',
        'block_class',
        'content_html',
        'params_json',
        'config_json',
        'language_code',
        'association_key',
        'view_access',
        'menu_assignment',
        'assigned_menu_ids',
        'publish_up',
        'publish_down',
        'sort_order',
        'is_active',
        'special_access',
        'owner',
    ];

    private const array BASELINE_WIDGET_COLUMNS = [
        'id',
        'widget_key',
        'title',
        'widget_type',
        'position_code',
        'theme_name',
        'block_class',
        'content_html',
        'config_json',
        'menu_assignment',
        'assigned_menu_ids',
        'language_code',
        'view_access',
        'show_title',
        'css_classes',
        'publish_up',
        'publish_down',
        'sort_order',
        'is_active',
        'special_access',
        'owner',
    ];

    private readonly string $tablePrefix;

    /** @var array<string, array<string, list<string>>> */
    private array $blocksByThemeCache = [];

    /** @var array<string, list<array<string, mixed>>>|null */
    private ?array $pluginsByPositionCache = null;

    /** @var array<int, bool>|null */
    private ?array $activeModulesCache = null;

    private bool $hasAnySeededWidgets = false;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /**
     * {@inheritdoc}
     */
    public function findBlocksForPosition(string $positionCode, string $themeName): array
    {
        if (!isset($this->blocksByThemeCache[$themeName])) {
            $this->blocksByThemeCache[$themeName] = $this->preloadBlocksForTheme($themeName);
        }

        return $this->blocksByThemeCache[$themeName][$positionCode]
            ?? $this->blocksByThemeCache[$themeName]['*']
            ?? [];
    }

    public function hasConfiguredWidgets(): bool
    {
        if ($this->pluginsByPositionCache === null) {
            $this->pluginsByPositionCache = $this->preloadPluginsByPosition();
        }

        return $this->hasAnySeededWidgets;
    }

    /**
     * Fetches active UI/CMS plugin definitions assigned to `$positionCode` and matching `$themeName`.
     *
     * @return list<array<string, mixed>>
     */
    public function findPluginsForPosition(string $positionCode, string $themeName = '*'): array
    {
        if ($this->pluginsByPositionCache === null) {
            $this->pluginsByPositionCache = $this->preloadPluginsByPosition();
        }

        $candidates = $this->pluginsByPositionCache[$positionCode] ?? [];
        if ($candidates === [] || $themeName === '' || $themeName === '*') {
            return $candidates;
        }

        return array_values(array_filter(
            $candidates,
            fn(array $row): bool => $this->matchesTheme((string) ($row['theme_name'] ?? '*'), $themeName)
        ));
    }

    /**
     * Lists declared template positions (`{prefix}core_layout_records`) for the active tier.
     *
     * @return list<array{theme_name: string, position_code: string, display_name: string}>
     */
    public function findDeclaredPositions(?string $themeName = null): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_layout_records');
        $hasFilter = $themeName !== null && trim($themeName) !== '' && trim($themeName) !== '*';
        $sql = $hasFilter
            ? "SELECT `theme_name`, `position_code`, `display_name` FROM {$table} "
                . 'WHERE `theme_name` IN (:theme, \'*\') ORDER BY `position_code` ASC'
            : "SELECT `theme_name`, `position_code`, `display_name` FROM {$table} ORDER BY `position_code` ASC";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($hasFilter ? [':theme' => trim((string) $themeName)] : []);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $out = [];
            foreach ($rows as $r) {
                if (is_array($r) && trim((string) ($r['position_code'] ?? '')) !== '') {
                    $out[] = [
                        'theme_name'    => (string) ($r['theme_name'] ?? '*'),
                        'position_code' => trim((string) $r['position_code']),
                        'display_name'  => (string) ($r['display_name'] ?? $r['position_code']),
                    ];
                }
            }
            return $out;
        } catch (Exception $e) {
            error_log('[SqlLayoutRepository] findDeclaredPositions notice: ' . $e->getMessage());
            return [];
        }
    }

    private function matchesTheme(string $rowTheme, string $requestedTheme): bool
    {
        $rt = strtolower(trim($rowTheme));
        $req = strtolower(trim($requestedTheme));
        if ($rt === '' || $rt === '*' || $rt === $req) {
            return true;
        }
        if ((str_starts_with($req, 'storefront_') || str_starts_with($req, 'shop_theme_')) && $rt === 'shop') {
            return true;
        }

        return $req === 'authenticated' && $rt === 'tabler';
    }

    /**
     * @return array<string, list<string>>
     */
    private function preloadBlocksForTheme(string $themeName): array
    {
        $positionsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_layout_records');
        $assignmentsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_layout_assignments');
        $sql = "SELECT p.`position_code`, a.`block_class`
                FROM {$assignmentsTable} a
                JOIN {$positionsTable} p ON a.`position_id` = p.`id`
                WHERE p.`theme_name` = :themeName
                  AND a.`is_active` = 1
                ORDER BY a.`sort_order` ASC";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':themeName' => $themeName]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $grouped = [];
            foreach ($rows as $row) {
                if (is_string($row) && $row !== '') {
                    $grouped['*'][] = $row;
                    continue;
                }
                $pos = is_array($row) ? (string) ($row['position_code'] ?? '') : '';
                $cls = is_array($row) ? (string) ($row['block_class'] ?? '') : '';
                if ($pos !== '' && $cls !== '') {
                    $grouped[$pos][] = $cls;
                }
            }

            return $grouped;
        } catch (Exception $e) {
            error_log('[SqlLayoutRepository] preloadBlocksForTheme notice: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function preloadPluginsByPosition(): array
    {
        $widgetsTable = $this->tablePrefix . 'core_layout_widgets';

        try {
            $safeTable = SqlIdentifierValidator::quote($widgetsTable);
            $colSql = $this->resolveWidgetColumnSql($widgetsTable);
            $sql = "SELECT {$colSql}
                    FROM {$safeTable}
                    WHERE `special_access` = 1
                    ORDER BY `sort_order` ASC, `id` ASC";

            $stmt = $this->pdo->query($sql);
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $this->hasAnySeededWidgets = $rows !== [];
            $grouped = [];
            foreach ($rows as $row) {
                if (
                    !is_array($row)
                    || (isset($row['is_active']) && (int) $row['is_active'] !== 1)
                    || !$this->isOwnerModuleActive($row)
                ) {
                    continue;
                }
                $normalized = HeadScriptPluginNormalizer::normalizePluginRow($row);
                $pos = trim((string) ($normalized['position_code'] ?? ''));
                if ($pos !== '') {
                    $grouped[$pos][] = $normalized;
                }
            }

            return $grouped;
        } catch (Exception $e) {
            error_log('[SqlLayoutRepository] preloadPluginsByPosition notice: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetches a single UI/CMS plugin record by its `widget_key`.
     *
     * @return array<string, mixed>|null
     */
    public function findPluginByKey(string $widgetKey): ?array
    {
        $widgetsTable = $this->tablePrefix . 'core_layout_widgets';

        try {
            $safeTable = SqlIdentifierValidator::quote($widgetsTable);
            $colSql = $this->resolveWidgetColumnSql($widgetsTable);
            $sql = "SELECT {$colSql}
                    FROM {$safeTable}
                    WHERE `widget_key` = :widgetKey
                    LIMIT 1";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':widgetKey' => $widgetKey]);
            /** @var mixed $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return (is_array($row) && $this->isOwnerModuleActive($row))
                ? HeadScriptPluginNormalizer::normalizePluginRow($row)
                : null;
        } catch (Exception $e) {
            error_log('[SqlLayoutRepository] findPluginByKey notice: ' . $e->getMessage());
            return null;
        }
    }

    /** @param array<string, mixed> $row */
    private function isOwnerModuleActive(array $row): bool
    {
        $ownerModId = isset($row['owner_module_id']) ? (int) $row['owner_module_id'] : 0;
        if ($ownerModId <= 0) {
            return true;
        }
        $activeMap = $this->loadActiveModulesMap();

        return $activeMap === [] || !array_key_exists($ownerModId, $activeMap) || $activeMap[$ownerModId];
    }

    /** @return array<int, bool> */
    private function loadActiveModulesMap(): array
    {
        if ($this->activeModulesCache !== null) {
            return $this->activeModulesCache;
        }
        $modTable = $this->tablePrefix . 'core_module_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable);
        $map = [];
        if (isset($cols['id'], $cols['is_active'])) {
            $saCheck = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
            try {
                $safe = SqlIdentifierValidator::quote($modTable);
                $stmt = $this->pdo->query(
                    "SELECT `id`, CASE WHEN `is_active` = 1{$saCheck} THEN 1 ELSE 0 END AS `ok` FROM {$safe}"
                );
                foreach (($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $r) {
                    $map[(int) $r['id']] = ((int) ($r['ok'] ?? 0)) === 1;
                }
            } catch (Exception $e) {
                error_log('[SqlLayoutRepository] loadActiveModulesMap notice: ' . $e->getMessage());
            }
        }

        return $this->activeModulesCache = $map;
    }

    private function resolveWidgetColumnSql(string $widgetsTable): string
    {
        $discovered = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $widgetsTable));
        $matched = array_values(array_intersect(self::ALLOWED_WIDGET_COLUMNS, $discovered));
        $columns = $matched !== [] ? $matched : self::BASELINE_WIDGET_COLUMNS;
        $exprs = array_map([SqlIdentifierValidator::class, 'quote'], $columns);
        if ($discovered !== []) {
            $safeTable = SqlIdentifierValidator::quote($widgetsTable);
            $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $widgetsTable, $safeTable);
            if ($coExpr !== null) {
                $exprs[] = $coExpr;
            } elseif (in_array(CoOwnerSnapshotColumn::COLUMN, $discovered, true)) {
                $exprs[] = SqlIdentifierValidator::quote(CoOwnerSnapshotColumn::COLUMN);
            }
        }

        return implode(', ', $exprs);
    }
}
