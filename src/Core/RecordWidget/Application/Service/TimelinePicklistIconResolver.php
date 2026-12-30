<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\RecordWidget\Infrastructure\Repository\SqlRecordTimelineQueryRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use WeakMap;

/**
 * Resolves metadata-driven picklist option icons and option catalogs strictly within the active tier
 * (`{prefix}core_module_records`, `{prefix}core_field_records`, `{prefix}core_picklist_value_records`)
 * with WeakMap per-connection caching and CBAC `PermissionGuard::canField()` enforcement.
 */
final class TimelinePicklistIconResolver implements ResettableCacheInterface
{
    private const array TIMELINE_MODULES = ['calendar', 'emails', 'documents'];

    /** @var WeakMap<PDO, array<string, array<string, list<array<string, mixed>>>>>|null */
    private static ?WeakMap $cache = null;

    public static function resetMemoryState(): void
    {
        self::$cache = null;
    }

    /**
     * Normalizes a Bootstrap Icon class (e.g. `bi bi-telephone` -> `bi-telephone`) for XSS-safe rendering.
     */
    public static function normalizeTimelineIcon(string $rawIcon): string
    {
        $clean = trim($rawIcon);
        if ($clean === '') {
            return '';
        }
        if (str_starts_with($clean, 'bi ')) {
            $clean = trim(substr($clean, 3));
        }

        return preg_match('/^[a-z0-9_ -]{2,64}$/i', $clean) === 1 ? $clean : '';
    }

    /**
     * Returns a lowercase `option_value => normalized_icon_class` lookup map when the field is readable.
     *
     * @return array<string, string>
     */
    public function resolveFieldIconMap(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        string $fieldKey,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $options = $this->resolveFieldOptions($pdo, $prefix, $moduleName, $fieldKey, $context, $guard, 'read');
        $map = [];
        foreach ($options as $opt) {
            $val = strtolower(trim($opt['value']));
            $icon = self::normalizeTimelineIcon($opt['icon_class']);
            if ($val !== '' && $icon !== '') {
                $map[$val] = $icon;
            }
        }

        return $map;
    }

    /**
     * Returns ordered active picklist options for `(moduleName, fieldKey)` when authorized by `canField`.
     *
     * @return list<array{value: string, label: string, icon_class: string, color: string, is_default: bool}>
     */
    public function resolveFieldOptions(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        string $fieldKey,
        PermissionContext $context,
        PermissionGuard $guard,
        string $mode = 'read',
    ): array {
        $mod = strtolower(trim($moduleName));
        $fld = strtolower(trim($fieldKey));
        if ($pdo === null || $mod === '' || $fld === '' || !$guard->canField($context, $mod, $fld, $mode)) {
            return [];
        }

        $safePrefix = TierRegistry::isValidPrefix(trim($prefix)) ? trim($prefix) : AppTier::workspace()->prefix();
        $tierMap = $this->loadTierCatalog($pdo, $safePrefix, $mod);

        /** @var list<array{value: string, label: string, icon_class: string, color: string, is_default: bool}> */
        return $tierMap[$mod . ':' . $fld] ?? [];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function loadTierCatalog(PDO $pdo, string $prefix, string $requestedModule): array
    {
        self::$cache ??= new WeakMap();
        $byPrefix = self::$cache[$pdo] ?? [];
        $cacheKey = in_array($requestedModule, self::TIMELINE_MODULES, true)
            ? $prefix
            : ($prefix . ':' . $requestedModule);
        if (isset($byPrefix[$cacheKey])) {
            return $byPrefix[$cacheKey];
        }

        $modules = in_array($requestedModule, self::TIMELINE_MODULES, true)
            ? self::TIMELINE_MODULES
            : [$requestedModule];
        $loaded = $this->queryPicklistCatalog($pdo, $prefix, $modules);
        $byPrefix[$cacheKey] = $loaded;
        self::$cache[$pdo] = $byPrefix;

        return $loaded;
    }

    /**
     * @param list<string> $modules
     * @return array<string, list<array<string, mixed>>>
     */
    private function queryPicklistCatalog(PDO $pdo, string $prefix, array $modules): array
    {
        $modTbl = $prefix . 'core_module_records';
        $fldTbl = $prefix . 'core_field_records';
        $valTbl = $prefix . 'core_picklist_value_records';
        $modCols = SqlTableSchemaHelper::getTableColumns($pdo, $modTbl);
        $fldCols = SqlTableSchemaHelper::getTableColumns($pdo, $fldTbl);
        $valCols = SqlTableSchemaHelper::getTableColumns($pdo, $valTbl);
        if ($modCols === [] || $fldCols === [] || $valCols === [] || !isset($fldCols['picklist_id'])) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($modules), '?'));
        $fldFilter = isset($fldCols['special_access']) ? ' AND f.`special_access` = 1' : '';
        $valFilter = isset($valCols['is_active']) ? ' AND pv.`is_active` = 1' : '';
        $iconCol = isset($valCols['icon_class']) ? 'pv.`icon_class`' : "'' AS `icon_class`";
        $colorCol = isset($valCols['color']) ? 'pv.`color`' : "'secondary' AS `color`";
        $defCol = isset($valCols['is_default']) ? 'pv.`is_default`' : '0 AS `is_default`';
        $orderCol = isset($valCols['sort_order']) ? 'pv.`sort_order` ASC, pv.`id` ASC' : 'pv.`id` ASC';

        $sql = 'SELECT m.`name` AS `mod_name`, f.`field_key`, pv.`value`, pv.`label`, '
            . "{$iconCol}, {$colorCol}, {$defCol} "
            . 'FROM ' . SqlIdentifierValidator::quote($fldTbl) . ' f '
            . 'INNER JOIN ' . SqlIdentifierValidator::quote($modTbl) . ' m ON m.`id` = f.`module_id` '
            . 'INNER JOIN ' . SqlIdentifierValidator::quote($valTbl) . ' pv ON pv.`picklist_id` = f.`picklist_id` '
            . "WHERE m.`name` IN ({$placeholders}) AND f.`picklist_id` IS NOT NULL{$fldFilter}{$valFilter} "
            . "ORDER BY {$orderCol}";

        $rows = (new SqlRecordTimelineQueryRepository($pdo))->fetchTimelineRows($sql, array_values($modules));

        $grouped = [];
        foreach ($rows as $row) {
            $key = strtolower(trim((string) ($row['mod_name'] ?? '')))
                . ':' . strtolower(trim((string) ($row['field_key'] ?? '')));
            $val = trim((string) ($row['value'] ?? ''));
            if ($val === '') {
                continue;
            }
            $grouped[$key][] = [
                'value'      => $val,
                'label'      => trim((string) ($row['label'] ?? $val)) ?: $val,
                'icon_class' => trim((string) ($row['icon_class'] ?? '')),
                'color'      => trim((string) ($row['color'] ?? 'secondary')) ?: 'secondary',
                'is_default' => ((int) ($row['is_default'] ?? 0) === 1),
            ];
        }

        return $grouped;
    }
}
