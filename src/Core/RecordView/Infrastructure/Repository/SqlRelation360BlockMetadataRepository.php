<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\RecordView\Application\Service\Relation360RowProjector;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;
use WeakMap;

/**
 * Loads authorized saved filters (`{prefix}core_filter_records`), readable fields (`{prefix}core_field_records`),
 * and picklist status options for 360° right-column related module blocks.
 */
final class SqlRelation360BlockMetadataRepository implements ResettableCacheInterface
{
    private const array SKIPPED_COLUMN_KEYS = [
        'id', 'c_uid', 'c_name', 'c_etag', 'sequence', 'special_access', 'password', 'password_hash',
        'api_key', 'secret', 'token', 'raw_mime', 'body_html', 'html_body', 'formatted_name',
        'is_favorite', 'is_pinned',
        'seller_snapshot_json', 'buyer_snapshot_json',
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

    /**
     * @return array{
     *     filters: list<array{
     *         id: int,
     *         label: string,
     *         is_default: bool,
     *         visible_fields: list<string>,
     *         default_sort: string,
     *         default_order: string,
     *         conditions: list<array<string, mixed>>
     *     }>,
     *     columns: list<array{key: string, label: string, uitype_id: int}>,
     *     primary_label: string,
     *     status_field: string,
     *     statuses: list<array{value: string, label: string}>
     * }
     */
    public function loadForTargetModule(
        PDO $pdo,
        string $prefix,
        string $targetModule,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $empty = [
            'filters' => [], 'columns' => [], 'primary_label' => 'Name', 'status_field' => '', 'statuses' => [],
        ];
        $safeMod = strtolower(trim($targetModule));
        if ($safeMod === '' || !$context->isAuthenticated() || !$guard->canView($context, 'module', $safeMod)) {
            return $empty;
        }
        $safePrefix = TierRegistry::isValidPrefix(trim($prefix)) ? trim($prefix) : AppTier::controlPlane()->prefix();
        self::$cache ??= new WeakMap();
        $cacheKey = $safePrefix . ':' . $safeMod . ':' . $context->actorUserId;
        $byPdo = self::$cache[$pdo] ?? [];
        if (isset($byPdo[$cacheKey])) {
            return $byPdo[$cacheKey];
        }

        $moduleId = $this->resolveModuleId($pdo, $safePrefix, $safeMod);
        if ($moduleId > 0) {
            [$columns, $statusField, $statusPicklistId, $primaryLabel] = $this->loadReadableColumnsAndStatusField(
                $pdo, $safePrefix, $moduleId, $safeMod, $context, $guard
            );
            $empty = [
                'filters'       => $this->loadAuthorizedFilters($pdo, $safePrefix, $moduleId, $context->actorUserId),
                'columns'       => $columns,
                'primary_label' => $primaryLabel,
                'status_field'  => $statusField,
                'statuses'      => $statusPicklistId > 0
                    ? $this->loadPicklistOptions($pdo, $safePrefix, $statusPicklistId)
                    : [],
            ];
            $byPdo[$cacheKey] = $empty;
            self::$cache[$pdo] = $byPdo;
        }

        return $empty;
    }

    private function resolveModuleId(PDO $pdo, string $prefix, string $moduleName): int
    {
        $modTable = $prefix . 'core_module_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $modTable) === []) {
            return 0;
        }
        $rows = $this->safeQuery(
            $pdo,
            'SELECT `id` FROM ' . SqlIdentifierValidator::quote($modTable)
            . ' WHERE `name` = :name AND `is_active` = 1 LIMIT 1',
            [':name' => $moduleName]
        );

        return (int) ($rows[0]['id'] ?? 0);
    }

    /** @return array{0: list<array{key: string, label: string, uitype_id: int}>, 1: string, 2: int, 3: string} */
    private function loadReadableColumnsAndStatusField(
        PDO $pdo,
        string $prefix,
        int $moduleId,
        string $targetMod,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $fieldTable = $prefix . 'core_field_records';
        $tableCols = SqlTableSchemaHelper::getTableColumns($pdo, $fieldTable);
        if ($tableCols === []) {
            return [[], '', 0, 'Name'];
        }
        $selPicklist = isset($tableCols['picklist_id']) ? ', `picklist_id`' : '';
        $selSystem = isset($tableCols['is_system']) ? ', `is_system`' : '';
        $activeWhere = isset($tableCols['special_access']) ? ' AND `special_access` = 1' : '';
        $orderCol = isset($tableCols['sort_order']) ? '`sort_order` ASC, `id` ASC' : '`id` ASC';
        $rows = $this->safeQuery(
            $pdo,
            'SELECT `field_key`, `label`, `uitype_id`' . $selPicklist . $selSystem
            . ' FROM ' . SqlIdentifierValidator::quote($fieldTable)
            . ' WHERE `module_id` = :mid' . $activeWhere . ' ORDER BY ' . $orderCol,
            [':mid' => $moduleId]
        );

        $hasPersonNamePair = $this->rowsContainPersonNamePair($rows);
        $primaryLabel = $this->resolvePrimaryFieldLabel($rows, $hasPersonNamePair);
        $columns = [];
        $statusField = '';
        $statusPicklistId = 0;
        foreach ($rows as $r) {
            $key = strtolower(trim((string) ($r['field_key'] ?? '')));
            $uitypeId = (int) ($r['uitype_id'] ?? UiTypeId::StringInput->value);
            if ($this->shouldSkipSelectableColumn(
                $r, $key, $uitypeId, $hasPersonNamePair, $targetMod, $context, $guard
            )) {
                continue;
            }
            $lbl = trim((string) ($r['label'] ?? ''));
            $columns[] = [
                'key'       => $key,
                'label'     => $lbl !== '' ? $lbl : ucfirst(str_replace('_', ' ', $key)),
                'uitype_id' => $uitypeId,
            ];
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

    /** @param list<array<string, mixed>> $rows */
    private function rowsContainPersonNamePair(array $rows): bool
    {
        $keys = array_map(static fn(array $r): string => strtolower(trim((string) ($r['field_key'] ?? ''))), $rows);

        return in_array('first_name', $keys, true) && in_array('last_name', $keys, true);
    }

    /** @param array<string, mixed> $row */
    private function shouldSkipSelectableColumn(
        array $row,
        string $key,
        int $uitypeId,
        bool $hasPersonNamePair,
        string $targetMod,
        PermissionContext $context,
        PermissionGuard $guard,
    ): bool {
        $isPersonPart = $hasPersonNamePair && in_array($key, ['first_name', 'last_name', 'full_name'], true);
        if ($key === '' || $isPersonPart || in_array($key, self::SKIPPED_COLUMN_KEYS, true)) {
            return true;
        }
        $isSystemNonTimestamp = (int) ($row['is_system'] ?? 0) === 1
            && !in_array($key, ['created_at', 'updated_at'], true);
        if ($isSystemNonTimestamp || in_array($uitypeId, self::NON_SCALAR_COLUMN_UITYPES, true)) {
            return true;
        }

        return !$guard->canField($context, $targetMod, $key, 'read');
    }

    /**
     * @return list<array{
     *     id: int,
     *     label: string,
     *     is_default: bool,
     *     visible_fields: list<string>,
     *     default_sort: string,
     *     default_order: string,
     *     conditions: list<array<string, mixed>>
     * }>
     */
    private function loadAuthorizedFilters(PDO $pdo, string $prefix, int $moduleId, int $actorUserId): array
    {
        $fltTable = $prefix . 'core_filter_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $fltTable);
        if ($cols === []) {
            return [];
        }
        $where = ['`module_id` = :mid'];
        $params = [':mid' => $moduleId];
        if (isset($cols['special_access'])) {
            $where[] = '`special_access` = 1';
        }
        if (isset($cols['status'])) {
            $where[] = "`status` = 'active'";
        }
        $scopeChecks = [];
        if (isset($cols['scope'])) {
            $scopeChecks[] = "`scope` = 'public'";
        }
        if (isset($cols['is_system'])) {
            $scopeChecks[] = '`is_system` = 1';
        }
        if (isset($cols['owner'])) {
            $scopeChecks[] = '`owner` = :uid_o';
            $params[':uid_o'] = $actorUserId;
        }
        if (isset($cols['created_by'])) {
            $scopeChecks[] = '`created_by` = :uid_c';
            $params[':uid_c'] = $actorUserId;
        }
        if ($scopeChecks !== []) {
            $where[] = '(' . implode(' OR ', $scopeChecks) . ')';
        }
        $sql = 'SELECT `id`, `label`, `visible_fields`, `default_sort`, `default_order`, `is_default`, `conditions`'
            . ' FROM ' . SqlIdentifierValidator::quote($fltTable)
            . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY `is_default` DESC, `id` ASC LIMIT 30';

        $filters = [];
        foreach ($this->safeQuery($pdo, $sql, $params) as $r) {
            $filters[] = [
                'id'             => (int) ($r['id'] ?? 0),
                'label'          => (string) ($r['label'] ?? ('#' . ($r['id'] ?? '0'))),
                'is_default'     => (bool) ($r['is_default'] ?? false),
                'visible_fields' => $this->decodeVisibleFields($r['visible_fields'] ?? null),
                'default_sort'   => (string) ($r['default_sort'] ?? 'id'),
                'default_order'  => strtoupper((string) ($r['default_order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC',
                'conditions'     => $this->decodeConditions($r['conditions'] ?? null),
            ];
        }

        return $filters;
    }

    /** @return list<array{value: string, label: string}> */
    private function loadPicklistOptions(PDO $pdo, string $prefix, int $picklistId): array
    {
        $optTable = $prefix . 'core_picklist_value_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $optTable);
        if ($cols === []) {
            return [];
        }
        $activeWhere = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        if (isset($cols['is_active'])) {
            $activeWhere .= ' AND `is_active` = 1';
        }
        $valCol = isset($cols['option_value']) ? '`option_value`' : '`value`';
        $lblCol = isset($cols['option_label']) ? '`option_label`' : '`label`';
        $orderCol = isset($cols['sort_order']) ? '`sort_order` ASC, `id` ASC' : '`id` ASC';
        $rows = $this->safeQuery(
            $pdo,
            "SELECT {$valCol} AS `val`, {$lblCol} AS `lbl` FROM " . SqlIdentifierValidator::quote($optTable)
            . ' WHERE `picklist_id` = :pid' . $activeWhere . ' ORDER BY ' . $orderCol . ' LIMIT 40',
            [':pid' => $picklistId]
        );
        $out = [];
        foreach ($rows as $r) {
            $v = trim((string) ($r['val'] ?? ''));
            if ($v !== '') {
                $out[] = ['value' => $v, 'label' => trim((string) ($r['lbl'] ?? '')) ?: $v];
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function decodeVisibleFields(mixed $raw): array
    {
        $decoded = $this->decodeJsonArray($raw);
        $list = is_array($decoded['columns'] ?? null) ? $decoded['columns'] : $decoded;
        $out = [];
        foreach ($list as $item) {
            $k = strtolower(trim((string) $item));
            if (preg_match('/^[a-z0-9_]{1,64}$/', $k) === 1 && !in_array($k, $out, true)) {
                $out[] = $k;
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function decodeConditions(mixed $raw): array
    {
        $decoded = $this->decodeJsonArray($raw);
        $rules = is_array($decoded['rules'] ?? null) ? $decoded['rules'] : $decoded;
        $out = [];
        foreach ($rules as $rule) {
            if (is_array($rule) && isset($rule['field']) && is_string($rule['field'])) {
                $out[] = $rule;
            }
        }

        return $out;
    }

    /** @return array<mixed, mixed> */
    private function decodeJsonArray(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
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
