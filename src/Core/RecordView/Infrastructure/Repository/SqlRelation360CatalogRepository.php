<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordView\Domain\Repository\Relation360CatalogRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of `Relation360CatalogRepositoryInterface` strictly scoped to the active tier prefix.
 *
 * @package App\Core\RecordView\Infrastructure\Repository
 */
final readonly class SqlRelation360CatalogRepository implements Relation360CatalogRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function queryActiveModuleRows(string $prefix): array
    {
        $modTable = $prefix . 'core_module_records';
        if (!SqlIdentifierValidator::isValid($modTable)) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable);
        if ($cols === []) {
            return [];
        }

        $sel = ['`id`', '`name`'];
        $optCols = [
            'label', 'table_name', 'route_url', 'icon_class', 'type',
            'has_line_items', 'system_key', 'view_defaults_json',
        ];
        foreach ($optCols as $optCol) {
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
        $sql = 'SELECT ' . implode(', ', $sel) . ' FROM '
            . SqlIdentifierValidator::quote($modTable) . $where . ' ORDER BY `id` ASC';

        return $this->fetchRows($sql);
    }

    /** @return list<array<string, mixed>> */
    public function query1mDefinitions(string $prefix, int $sourceModuleId): array
    {
        $relTable = $prefix . 'core_relation_1m_records';
        $modTable = $prefix . 'core_module_records';
        if (
            $sourceModuleId <= 0
            || !SqlIdentifierValidator::isValid($relTable)
            || !SqlIdentifierValidator::isValid($modTable)
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $relTable) === []
        ) {
            return [];
        }

        $sql = 'SELECT r.`name`, r.`label`, r.`target_field_key`, r.`allowed_actions`, '
            . 'm.`name` AS `target_name`, m.`label` AS `target_module_label`, m.`table_name` AS `target_table`, '
            . 'm.`route_url` AS `target_route_url`, m.`icon_class` AS `target_icon` '
            . 'FROM ' . SqlIdentifierValidator::quote($relTable) . ' r '
            . 'INNER JOIN ' . SqlIdentifierValidator::quote($modTable) . ' m ON m.`id` = r.`target_module_id` '
            . 'WHERE r.`source_module_id` = :sid AND r.`is_active` = 1 AND m.`is_active` = 1 '
            . 'ORDER BY r.`sort_order` ASC, r.`id` ASC';

        return $this->fetchRows($sql, [':sid' => $sourceModuleId]);
    }

    /** @return list<array<string, mixed>> */
    public function queryActiveMmRelationRows(string $prefix): array
    {
        $mmTable = $prefix . 'core_relation_mm_records';
        if (!SqlIdentifierValidator::isValid($mmTable)) {
            return [];
        }
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $mmTable) === []) {
            return [];
        }

        $sql = 'SELECT `name`, `label`, `source_module_ids`, `target_module_ids`, '
            . '`intermediate_table`, `allowed_actions` '
            . 'FROM ' . SqlIdentifierValidator::quote($mmTable)
            . ' WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC';

        return $this->fetchRows($sql);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchRows(string $sql, array $params = []): array
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            return [];
        }

        try {
            $stmt = $this->pdo->prepare($trimmed);
            $stmt->execute($params);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlRelation360CatalogRepository] ' . $e->getMessage());

            return [];
        }
    }
}
