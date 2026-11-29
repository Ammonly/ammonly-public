<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * Reads active module, `1:M`, and `M:M` relation catalog metadata for 360° Record Views.
 */
final readonly class Relation360CatalogLoader
{
    /** @return array<string, mixed>|null */
    public function findActiveModuleRow(PDO $pdo, string $prefix, string $moduleName): ?array
    {
        $modTable = $prefix . 'core_module_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $modTable) === []) {
            return null;
        }
        $rows = $this->safeFetch(
            $pdo,
            'SELECT `id`, `name`, `label`, `table_name`, `route_url`, `icon_class` FROM '
            . SqlIdentifierValidator::quote($modTable) . ' WHERE `name` = :n AND `is_active` = 1 LIMIT 1',
            [':n' => $moduleName]
        );

        return $rows[0] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function findActiveModuleRowById(PDO $pdo, string $prefix, int $moduleId): ?array
    {
        $modTable = $prefix . 'core_module_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $modTable) === []) {
            return null;
        }
        $rows = $this->safeFetch(
            $pdo,
            'SELECT `id`, `name`, `label`, `table_name`, `route_url`, `icon_class` FROM '
            . SqlIdentifierValidator::quote($modTable) . ' WHERE `id` = :id AND `is_active` = 1 LIMIT 1',
            [':id' => $moduleId]
        );

        return $rows[0] ?? null;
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
        $relTable = $prefix . 'core_relation_1m_records';
        $modTable = $prefix . 'core_module_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $relTable) === []) {
            return [];
        }
        $sql = 'SELECT r.`name`, r.`label`, r.`target_field_key`, r.`allowed_actions`, '
            . 'm.`name` AS `target_name`, m.`table_name` AS `target_table`, '
            . 'm.`route_url` AS `target_route_url`, m.`icon_class` AS `target_icon` '
            . 'FROM ' . SqlIdentifierValidator::quote($relTable) . ' r '
            . 'INNER JOIN ' . SqlIdentifierValidator::quote($modTable) . ' m ON m.`id` = r.`target_module_id` '
            . 'WHERE r.`source_module_id` = :sid AND r.`is_active` = 1 AND m.`is_active` = 1 '
            . 'ORDER BY r.`sort_order` ASC, r.`id` ASC';

        return $this->safeFetch($pdo, $sql, [':sid' => $srcModuleId]);
    }

    /** @return list<array<string, mixed>> */
    public function loadMmDefinitions(PDO $pdo, string $prefix, int $srcModuleId): array
    {
        $mmTable = $prefix . 'core_relation_mm_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $mmTable) === []) {
            return [];
        }
        $sql = 'SELECT `name`, `label`, `source_module_ids`, `target_module_ids`, '
            . '`intermediate_table`, `allowed_actions` '
            . 'FROM ' . SqlIdentifierValidator::quote($mmTable)
            . ' WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC';
        $rows = $this->safeFetch($pdo, $sql, []);

        return array_values(array_filter($rows, static function (array $r) use ($srcModuleId): bool {
            $ids = json_decode((string) ($r['source_module_ids'] ?? '[]'), true);

            return is_array($ids) && in_array($srcModuleId, array_map('intval', $ids), true);
        }));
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
