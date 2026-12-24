<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;
use WeakMap;

/**
 * Reads active module, `1:M`, and `M:M` relation catalog metadata for 360° Record Views.
 */
final class Relation360CatalogLoader implements ResettableCacheInterface
{
    /** @var WeakMap<PDO, array<string, list<array<string, mixed>>>>|null */
    private static ?WeakMap $moduleRows = null;

    /** @var WeakMap<PDO, array<string, list<array<string, mixed>>>>|null */
    private static ?WeakMap $mmRelationRows = null;

    /** @var WeakMap<PDO, array<string, list<array<string, mixed>>>>|null */
    private static ?WeakMap $rel1mRows = null;

    public static function resetMemoryState(): void
    {
        self::$moduleRows = null;
        self::$mmRelationRows = null;
        self::$rel1mRows = null;
    }

    /** @return array<string, mixed>|null */
    public function findActiveModuleRow(PDO $pdo, string $prefix, string $moduleName): ?array
    {
        foreach ($this->activeModuleRows($pdo, $prefix) as $row) {
            if ((string) $row['name'] === $moduleName) {
                return $row;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function findActiveModuleRowById(PDO $pdo, string $prefix, int $moduleId): ?array
    {
        foreach ($this->activeModuleRows($pdo, $prefix) as $row) {
            if ((int) $row['id'] === $moduleId) {
                return $row;
            }
        }

        return null;
    }

    /** @return array<string, array<string, mixed>> */
    public function findActiveModulesByName(PDO $pdo, string $prefix): array
    {
        $map = [];
        foreach ($this->activeModuleRows($pdo, $prefix) as $row) {
            $name = strtolower(trim((string) ($row['name'] ?? '')));
            if ($name !== '') {
                $map[$name] = $row;
            }
        }

        return $map;
    }

    /**
     * Active module rows of one tier, read once per connection and request: a 360 view resolves the source
     * module, every relation target and every parent link, which used to cost one catalog query each.
     *
     * @return list<array<string, mixed>>
     */
    private function activeModuleRows(PDO $pdo, string $prefix): array
    {
        self::$moduleRows ??= new WeakMap();
        $byPrefix = self::$moduleRows[$pdo] ?? [];
        if (!isset($byPrefix[$prefix])) {
            $byPrefix[$prefix] = $this->queryActiveModuleRows($pdo, $prefix . 'core_module_records');
            self::$moduleRows[$pdo] = $byPrefix;
        }

        return $byPrefix[$prefix];
    }

    /** @return list<array<string, mixed>> */
    private function queryActiveModuleRows(PDO $pdo, string $modTable): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $modTable);
        if ($cols === []) {
            return [];
        }
        $sel = ['`id`', '`name`'];
        foreach (['label', 'table_name', 'route_url', 'icon_class', 'type', 'has_inventory'] as $optCol) {
            if (isset($cols[$optCol])) {
                $sel[] = SqlIdentifierValidator::quote($optCol);
            }
        }
        $whereParts = [];
        if (isset($cols['is_active'])) {
            $whereParts[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $whereParts[] = '`special_access` = 1';
        }
        $where = $whereParts !== [] ? ' WHERE ' . implode(' AND ', $whereParts) : '';

        return $this->safeFetch(
            $pdo,
            'SELECT ' . implode(', ', $sel) . ' FROM '
            . SqlIdentifierValidator::quote($modTable) . $where . ' ORDER BY `id` ASC',
            []
        );
    }

    /** @param array<string, mixed>|null $modRow */
    public function resolvePhysicalTable(PDO $pdo, string $prefix, string $modName, ?array $modRow): ?string
    {
        $rawTable = (string) ($modRow['table_name'] ?? $modRow['target_table'] ?? '');
        $candidates = [];
        if ($rawTable !== '') {
            $candidates[] = TierRegistry::replaceTablePrefix($rawTable, $prefix);
        }
        $candidates[] = $prefix . 'mod_' . $modName . '_records';
        foreach (array_unique($candidates) as $cand) {
            if (SqlIdentifierValidator::isValid($cand) && SqlTableSchemaHelper::getTableColumns($pdo, $cand) !== []) {
                return $cand;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function load1mDefinitions(PDO $pdo, string $prefix, int $srcModuleId): array
    {
        self::$rel1mRows ??= new WeakMap();
        $cacheKey = $prefix . ':' . $srcModuleId;
        $byKey = self::$rel1mRows[$pdo] ?? [];
        if (isset($byKey[$cacheKey])) {
            return $byKey[$cacheKey];
        }
        $relTable = $prefix . 'core_relation_1m_records';
        $modTable = $prefix . 'core_module_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $relTable) === []) {
            $byKey[$cacheKey] = [];
            self::$rel1mRows[$pdo] = $byKey;
            return [];
        }
        $sql = 'SELECT r.`name`, r.`label`, r.`target_field_key`, r.`allowed_actions`, '
            . 'm.`name` AS `target_name`, m.`label` AS `target_module_label`, m.`table_name` AS `target_table`, '
            . 'm.`route_url` AS `target_route_url`, m.`icon_class` AS `target_icon` '
            . 'FROM ' . SqlIdentifierValidator::quote($relTable) . ' r '
            . 'INNER JOIN ' . SqlIdentifierValidator::quote($modTable) . ' m ON m.`id` = r.`target_module_id` '
            . 'WHERE r.`source_module_id` = :sid AND r.`is_active` = 1 AND m.`is_active` = 1 '
            . 'ORDER BY r.`sort_order` ASC, r.`id` ASC';
        $byKey[$cacheKey] = $this->safeFetch($pdo, $sql, [':sid' => $srcModuleId]);
        self::$rel1mRows[$pdo] = $byKey;

        return $byKey[$cacheKey];
    }

    /** @return list<array<string, mixed>> */
    public function loadMmDefinitions(PDO $pdo, string $prefix, int $srcModuleId): array
    {
        $matched = [];
        foreach ($this->activeMmRelationRows($pdo, $prefix) as $row) {
            $rawSrc = json_decode((string) ($row['source_module_ids'] ?? '[]'), true);
            $rawTgt = json_decode((string) ($row['target_module_ids'] ?? '[]'), true);
            $srcIds = is_array($rawSrc) ? array_map('intval', $rawSrc) : [];
            $tgtIds = is_array($rawTgt) ? array_map('intval', $rawTgt) : [];
            $inSrc = in_array($srcModuleId, $srcIds, true);
            $inTgt = in_array($srcModuleId, $tgtIds, true);
            if ($inSrc || $inTgt) {
                $peerIds = $inSrc ? $tgtIds : $srcIds;
                if ($inSrc && $inTgt) {
                    $peerIds = array_values(array_unique([...$tgtIds, ...$srcIds]));
                }
                $row['_peer_module_ids'] = $peerIds;
                $matched[] = $row;
            }
        }

        return $matched;
    }

    /** @return list<array<string, mixed>> */
    private function activeMmRelationRows(PDO $pdo, string $prefix): array
    {
        self::$mmRelationRows ??= new WeakMap();
        $byPrefix = self::$mmRelationRows[$pdo] ?? [];
        if (!isset($byPrefix[$prefix])) {
            $mmTable = $prefix . 'core_relation_mm_records';
            $byPrefix[$prefix] = SqlTableSchemaHelper::getTableColumns($pdo, $mmTable) === []
                ? []
                : $this->safeFetch(
                    $pdo,
                    'SELECT `name`, `label`, `source_module_ids`, `target_module_ids`, '
                    . '`intermediate_table`, `allowed_actions` '
                    . 'FROM ' . SqlIdentifierValidator::quote($mmTable)
                    . ' WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC',
                    []
                );
            self::$mmRelationRows[$pdo] = $byPrefix;
        }

        return $byPrefix[$prefix];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function safeFetch(PDO $pdo, string $sql, array $params): array
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[Relation360CatalogLoader] ' . $e->getMessage());

            return [];
        }
    }
}
