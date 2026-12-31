<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\{PermissionContext, UiTypeId};
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\RecordView\Application\Service\Relation360RowProjector;
use App\Core\Tier\Domain\{Model\AppTier, Service\TierRegistry};
use PDO;
use PDOException;
use WeakMap;

/** Loads authorized saved filters, readable fields, and status options for 360° related module blocks. */
final class SqlRelation360BlockMetadataRepository implements ResettableCacheInterface
{
    private const array SKIPPED_COLUMN_KEYS = [
        'id', 'c_uid', 'c_name', 'c_etag', 'sequence', 'special_access', 'password', 'password_hash',
        'api_key', 'secret', 'token', 'raw_mime', 'body_html', 'html_body', 'formatted_name',
        'is_favorite', 'is_pinned', 'seller_snapshot_json', 'buyer_snapshot_json',
        'address_building_number', 'address_apartment_number',
    ];

    private const array NON_SCALAR_COLUMN_UITYPES = [
        UiTypeId::TextArea->value, UiTypeId::VirtualComposite->value, UiTypeId::Favorite->value,
        UiTypeId::Pin->value, UiTypeId::Relation1mPicklist->value, UiTypeId::RelationPolymorphic->value,
        UiTypeId::SharedEmails->value, UiTypeId::RelationMmBadges->value, UiTypeId::VirtualRelationOmnibox->value,
        UiTypeId::CounterpartyRoles->value, UiTypeId::JsonDisplay->value,
    ];

    /** @var WeakMap<PDO, array<string, array<string, mixed>>>|null */
    private static ?WeakMap $cache = null;

    public static function resetMemoryState(): void { self::$cache = null; }

    /** @return array<string, mixed> */
    public function loadForTargetModule(
        PDO $pdo, string $prefix, string $targetModule, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $safeMod = strtolower(trim($targetModule));
        return $this->preloadForTargetModules($pdo, $prefix, [$safeMod], $context, $guard)[$safeMod]
            ?? $this->emptyMetadata();
    }

    /** @param list<string> $targetModules
     *  @return array<string, array<string, mixed>> */
    public function preloadForTargetModules(
        PDO $pdo, string $prefix, array $targetModules, PermissionContext $context, PermissionGuard $guard,
    ): array {
        if (!$context->isAuthenticated() || $targetModules === []) {
            return [];
        }
        $safePrefix = TierRegistry::isValidPrefix(trim($prefix)) ? trim($prefix) : AppTier::controlPlane()->prefix();
        if (self::$cache === null) {
            /** @var WeakMap<PDO, array<string, array<string, mixed>>> $initMap */
            $initMap = new WeakMap();
            self::$cache = $initMap;
        }
        $byPdo = self::$cache[$pdo] ?? [];
        [$out, $missing] = $this->partitionCachedTargets($targetModules, $safePrefix, $byPdo, $context, $guard);
        if ($missing !== []) {
            $hydrated = $this->hydrateUncachedModules($pdo, $safePrefix, array_keys($missing), $context, $guard);
            foreach ($missing as $mod => $cacheKey) {
                if (isset($hydrated[$mod])) {
                    $byPdo[$cacheKey] = $hydrated[$mod];
                }
                $out[$mod] = $hydrated[$mod] ?? $this->emptyMetadata();
            }
            self::$cache[$pdo] = $byPdo;
        }
        return $out;
    }

    /** @param list<string> $targetModules
     *  @param array<string, array<string, mixed>> $byPdo
     *  @return array{0: array<string, array<string, mixed>>, 1: array<string, string>} */
    private function partitionCachedTargets(
        array $targetModules, string $prefix, array $byPdo, PermissionContext $ctx, PermissionGuard $guard,
    ): array {
        $out = [];
        $missing = [];
        foreach ($targetModules as $rawMod) {
            $mod = strtolower(trim($rawMod));
            if ($mod === '' || isset($out[$mod]) || isset($missing[$mod])) {
                continue;
            }
            if (!$guard->canView($ctx, 'module', $mod)) {
                $out[$mod] = $this->emptyMetadata();
                continue;
            }
            $key = $prefix . ':' . $mod . ':' . $ctx->actorUserId;
            if (isset($byPdo[$key])) {
                $out[$mod] = $byPdo[$key];
            } else {
                $missing[$mod] = $key;
            }
        }
        return [$out, $missing];
    }

    /** @param list<string> $moduleNames
     *  @return array<string, array<string, mixed>> */
    private function hydrateUncachedModules(
        PDO $pdo, string $prefix, array $moduleNames, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $modIdsByName = $this->resolveModuleIds($pdo, $prefix, $moduleNames);
        if ($modIdsByName === []) {
            return [];
        }
        $moduleIds = array_values(array_unique(array_values($modIdsByName)));
        $fieldsByMid = $this->loadFieldRowsByModuleIds($pdo, $prefix, $moduleIds);
        $filtersByMid = $this->loadAuthorizedFiltersByModuleIds($pdo, $prefix, $moduleIds, $context->actorUserId);
        $parsedCols = [];
        $picklistIds = [];
        foreach ($modIdsByName as $modName => $mid) {
            [$cols, $stField, $stPickId, $primLbl] = $this->extractReadableColumns(
                $fieldsByMid[$mid] ?? [], $modName, $context, $guard
            );
            $parsedCols[$modName] = [$mid, $cols, $stField, $stPickId, $primLbl];
            if ($stPickId > 0) {
                $picklistIds[$stPickId] = $stPickId;
            }
        }
        $optionsByPid = $picklistIds !== []
            ? $this->loadPicklistOptionsByIds($pdo, $prefix, array_values($picklistIds)) : [];
        $hydrated = [];
        foreach ($parsedCols as $modName => [$mid, $cols, $stField, $stPickId, $primLbl]) {
            $hydrated[$modName] = [
                'filters' => $filtersByMid[$mid] ?? [], 'columns' => $cols, 'primary_label' => $primLbl,
                'status_field' => $stField, 'statuses' => $stPickId > 0 ? ($optionsByPid[$stPickId] ?? []) : [],
            ];
        }
        return $hydrated;
    }

    /** @param list<string> $moduleNames
     *  @return array<string, int> */
    private function resolveModuleIds(PDO $pdo, string $prefix, array $moduleNames): array
    {
        $modTable = $prefix . 'core_module_records';
        if ($moduleNames === [] || SqlTableSchemaHelper::getTableColumns($pdo, $modTable) === []) {
            return [];
        }
        [$inSql, $params] = $this->buildInPlaceholders('m', $moduleNames);
        $rows = $this->safeQuery(
            $pdo, 'SELECT `id`, `name` FROM ' . SqlIdentifierValidator::quote($modTable)
            . " WHERE `is_active` = 1 AND `name` IN ({$inSql})", $params
        );
        $map = [];
        foreach ($rows as $r) {
            $name = strtolower(trim((string) ($r['name'] ?? '')));
            if ($name !== '' && ($id = (int) ($r['id'] ?? 0)) > 0) {
                $map[$name] = $id;
            }
        }
        return $map;
    }

    /** @param list<int> $moduleIds
     *  @return array<int, list<array<string, mixed>>> */
    private function loadFieldRowsByModuleIds(PDO $pdo, string $prefix, array $moduleIds): array
    {
        $fieldTable = $prefix . 'core_field_records';
        $tableCols = SqlTableSchemaHelper::getTableColumns($pdo, $fieldTable);
        if ($moduleIds === [] || $tableCols === []) {
            return [];
        }
        $selPick = isset($tableCols['picklist_id']) ? ', `picklist_id`' : '';
        $selSys = isset($tableCols['is_system']) ? ', `is_system`' : '';
        $activeWhere = isset($tableCols['special_access']) ? ' AND `special_access` = 1' : '';
        $orderCol = isset($tableCols['sort_order']) ? '`module_id` ASC, `sort_order` ASC, `id` ASC' : '`id` ASC';
        [$inSql, $params] = $this->buildInPlaceholders('fid', $moduleIds);
        $rows = $this->safeQuery(
            $pdo, 'SELECT `module_id`, `field_key`, `label`, `uitype_id`' . $selPick . $selSys
            . ' FROM ' . SqlIdentifierValidator::quote($fieldTable)
            . " WHERE `module_id` IN ({$inSql}){$activeWhere} ORDER BY {$orderCol}", $params
        );
        $grouped = [];
        foreach ($rows as $r) {
            $grouped[(int) ($r['module_id'] ?? 0)][] = $r;
        }
        return $grouped;
    }

    /** @param list<array<string, mixed>> $rows */
    private function extractReadableColumns(
        array $rows, string $targetMod, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $keys = array_map(static fn(array $r): string => strtolower(trim((string) ($r['field_key'] ?? ''))), $rows);
        $hasPerson = in_array('first_name', $keys, true) && in_array('last_name', $keys, true);
        $primaryLabel = $this->resolvePrimaryFieldLabel($rows, $hasPerson);
        $columns = [];
        $statusField = '';
        $statusPicklistId = 0;
        foreach ($rows as $r) {
            $key = strtolower(trim((string) ($r['field_key'] ?? '')));
            $uitypeId = (int) ($r['uitype_id'] ?? UiTypeId::StringInput->value);
            if ($this->shouldSkipSelectableColumn($r, $key, $uitypeId, $hasPerson, $targetMod, $context, $guard)) {
                continue;
            }
            $lbl = trim((string) ($r['label'] ?? ''));
            $columns[] = ['key' => $key, 'label' => $lbl !== '' ? $lbl : ucfirst(str_replace('_', ' ', $key)),
                'uitype_id' => $uitypeId];
            if ($statusField === '' && in_array($key, Relation360RowProjector::STATUS_CANDIDATES, true)) {
                $statusField = $key;
                $statusPicklistId = (int) ($r['picklist_id'] ?? 0);
            }
        }
        return [$columns, $statusField, $statusPicklistId, $primaryLabel];
    }

    /** @param list<array<string, mixed>> $rows */
    private function resolvePrimaryFieldLabel(array $rows, bool $hasPersonNamePair): string
    {
        if ($hasPersonNamePair) {
            return 'Full Name';
        }
        foreach ($rows as $r) {
            $k = strtolower(trim((string) ($r['field_key'] ?? '')));
            if (in_array($k, Relation360RowProjector::TITLE_CANDIDATES, true)) {
                $lbl = trim((string) ($r['label'] ?? ''));
                return $lbl !== '' ? $lbl : ucfirst(str_replace('_', ' ', $k));
            }
        }
        return 'Name';
    }

    /** @param array<string, mixed> $row */
    private function shouldSkipSelectableColumn(
        array $row, string $key, int $uitypeId, bool $hasPersonNamePair,
        string $targetMod, PermissionContext $context, PermissionGuard $guard,
    ): bool {
        $isPersonPart = $hasPersonNamePair && in_array($key, ['first_name', 'last_name', 'full_name'], true);
        if ($key === '' || $isPersonPart || in_array($key, self::SKIPPED_COLUMN_KEYS, true)) {
            return true;
        }
        $isSys = (int) ($row['is_system'] ?? 0) === 1 && !in_array($key, ['created_at', 'updated_at'], true);
        if ($isSys || in_array($uitypeId, self::NON_SCALAR_COLUMN_UITYPES, true)) {
            return true;
        }
        return !$guard->canField($context, $targetMod, $key, 'read');
    }

    /** @param list<int> $moduleIds
     *  @return array<int, list<array<string, mixed>>> */
    private function loadAuthorizedFiltersByModuleIds(PDO $pdo, string $prefix, array $moduleIds, int $actorId): array
    {
        $fltTable = $prefix . 'core_filter_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $fltTable);
        if ($moduleIds === [] || $cols === []) {
            return [];
        }
        [$inSql, $params] = $this->buildInPlaceholders('flm', $moduleIds);
        $where = array_values(array_filter([
            "`module_id` IN ({$inSql})",
            isset($cols['special_access']) ? '`special_access` = 1' : '',
            isset($cols['status']) ? "`status` = 'active'" : '',
            $this->buildFilterScopePredicate($cols, $actorId, $params),
        ]));
        $sql = 'SELECT `module_id`, `id`, `label`, `visible_fields`, `default_sort`, `default_order`, '
            . '`is_default`, `conditions` FROM ' . SqlIdentifierValidator::quote($fltTable)
            . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY `is_default` DESC, `id` ASC';
        $byMid = [];
        foreach ($this->safeQuery($pdo, $sql, $params) as $r) {
            $mid = (int) ($r['module_id'] ?? 0);
            if (count($byMid[$mid] ?? []) < 30) {
                $byMid[$mid][] = [
                    'id' => (int) ($r['id'] ?? 0), 'label' => (string) ($r['label'] ?? ('#' . ($r['id'] ?? '0'))),
                    'is_default' => (bool) ($r['is_default'] ?? false),
                    'visible_fields' => $this->decodeVisibleFields($r['visible_fields'] ?? null),
                    'default_sort' => (string) ($r['default_sort'] ?? 'id'),
                    'default_order' => strtoupper((string) ($r['default_order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC',
                    'conditions' => $this->decodeConditions($r['conditions'] ?? null),
                ];
            }
        }
        return $byMid;
    }

    /** @param array<string, mixed> $cols
     *  @param array<string, mixed> $params */
    private function buildFilterScopePredicate(array $cols, int $actorId, array &$params): string
    {
        $checks = array_values(array_filter([
            isset($cols['scope']) ? "`scope` = 'public'" : '', isset($cols['is_system']) ? '`is_system` = 1' : '',
            isset($cols['owner']) ? '`owner` = :uid_o' : '', isset($cols['created_by']) ? '`created_by` = :uid_c' : '',
        ]));
        if (isset($cols['owner'])) {
            $params[':uid_o'] = $actorId;
        }
        if (isset($cols['created_by'])) {
            $params[':uid_c'] = $actorId;
        }
        return $checks !== [] ? '(' . implode(' OR ', $checks) . ')' : '';
    }

    /** @param list<int> $picklistIds
     *  @return array<int, list<array{value: string, label: string}>> */
    private function loadPicklistOptionsByIds(PDO $pdo, string $prefix, array $picklistIds): array
    {
        $optTable = $prefix . 'core_picklist_value_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $optTable);
        if ($picklistIds === [] || $cols === []) {
            return [];
        }
        $activeWhere = (isset($cols['special_access']) ? ' AND `special_access` = 1' : '')
            . (isset($cols['is_active']) ? ' AND `is_active` = 1' : '');
        $valCol = isset($cols['option_value']) ? '`option_value`' : '`value`';
        $lblCol = isset($cols['option_label']) ? '`option_label`' : '`label`';
        $orderCol = isset($cols['sort_order']) ? '`picklist_id` ASC, `sort_order` ASC, `id` ASC' : '`id` ASC';
        [$inSql, $params] = $this->buildInPlaceholders('pid', $picklistIds);
        $rows = $this->safeQuery(
            $pdo, "SELECT `picklist_id`, {$valCol} AS `val`, {$lblCol} AS `lbl` FROM "
            . SqlIdentifierValidator::quote($optTable)
            . " WHERE `picklist_id` IN ({$inSql}){$activeWhere} ORDER BY {$orderCol}", $params
        );
        $byPid = [];
        foreach ($rows as $r) {
            $pid = (int) ($r['picklist_id'] ?? 0);
            $v = trim((string) ($r['val'] ?? ''));
            if ($v !== '' && count($byPid[$pid] ?? []) < 40) {
                $byPid[$pid][] = ['value' => $v, 'label' => trim((string) ($r['lbl'] ?? '')) ?: $v];
            }
        }
        return $byPid;
    }

    /** @param list<int|string> $values
     *  @return array{0: string, 1: array<string, int|string>} */
    private function buildInPlaceholders(string $tag, array $values): array
    {
        [$placeholders, $params] = [[], []];
        foreach (array_values($values) as $i => $val) {
            $placeholders[] = ':' . $tag . '_' . $i;
            $params[':' . $tag . '_' . $i] = $val;
        }
        return [implode(', ', $placeholders), $params];
    }

    /** @return array<string, mixed> */
    private function emptyMetadata(): array
    {
        return ['filters' => [], 'columns' => [], 'primary_label' => 'Name', 'status_field' => '', 'statuses' => []];
    }

    /** @return list<string> */
    private function decodeVisibleFields(mixed $raw): array
    {
        $arr = is_array($d = is_string($raw) ? json_decode($raw, true) : $raw) ? $d : [];
        $out = [];
        foreach (is_array($arr['columns'] ?? null) ? $arr['columns'] : $arr as $item) {
            if (preg_match('/^[a-z0-9_]{1,64}$/', $k = strtolower(trim((string) $item))) === 1) {
                $out[$k] = $k;
            }
        }
        return array_values($out);
    }

    /** @return list<array<string, mixed>> */
    private function decodeConditions(mixed $raw): array
    {
        $arr = is_array($d = is_string($raw) ? json_decode($raw, true) : $raw) ? $d : [];
        return array_values(array_filter(
            is_array($arr['rules'] ?? null) ? $arr['rules'] : $arr,
            static fn(mixed $r): bool => is_array($r) && isset($r['field']) && is_string($r['field'])
        ));
    }

    /** @param array<string, mixed> $params
     *  @return list<array<string, mixed>> */
    private function safeQuery(PDO $pdo, string $sql, array $params): array
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlRelation360BlockMetadataRepository] ' . $e->getMessage());
            return [];
        }
    }
}
