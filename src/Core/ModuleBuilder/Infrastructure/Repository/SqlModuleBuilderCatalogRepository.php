<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\ModuleBuilder\Domain\Repository\ModuleBuilderCatalogRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of ModuleBuilderCatalogRepositoryInterface for module wizard metadata and definition lookups.
 */
final readonly class SqlModuleBuilderCatalogRepository implements ModuleBuilderCatalogRepositoryInterface
{
    private const string DEFAULT_MODULE_ICON = 'bi bi-box-seam';

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
    ) {
    }

    public function loadHydratedUiTypes(): array
    {
        return SqlUiTypeCatalogLoader::loadAndHydrate($this->pdo, $this->tablePrefix);
    }

    public function fetchActiveModules(): array
    {
        $mStmt = $this->pdo->query(
            "SELECT id, name, label, icon_class FROM {$this->tablePrefix}core_module_records "
            . 'WHERE is_active = 1 ORDER BY label ASC'
        );
        $modules = [];
        if ($mStmt !== false) {
            while ($row = $mStmt->fetch(PDO::FETCH_ASSOC)) {
                $modules[] = [
                    'id' => (int) $row['id'],
                    'name' => (string) $row['name'],
                    'label' => (string) $row['label'],
                    'icon' => (string) ($row['icon_class'] ?? self::DEFAULT_MODULE_ICON),
                ];
            }
        }

        return $modules;
    }

    public function fetchPicklists(): array
    {
        $picklists = [];
        try {
            $pStmt = $this->pdo->query(
                "SELECT id, name, label FROM {$this->tablePrefix}core_picklist_records ORDER BY label ASC"
            );
            if ($pStmt !== false) {
                while ($pRow = $pStmt->fetch(PDO::FETCH_ASSOC)) {
                    $picklists[] = [
                        'id' => (int) $pRow['id'],
                        'name' => (string) $pRow['name'],
                        'label' => (string) $pRow['label'],
                    ];
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $picklists;
    }

    public function fetchProfiles(): array
    {
        try {
            return $this->queryProfileTable("{$this->tablePrefix}mod_profiles_records");
        } catch (Exception $primaryErr) {
            error_log('[SqlModuleBuilderCatalogRepository] mod_profiles fallback: ' . $primaryErr->getMessage());
            try {
                return $this->queryProfileTable("{$this->tablePrefix}core_profile_records");
            } catch (Exception $e) {
                error_log($e->getMessage());

                return [];
            }
        }
    }

    public function findModuleDefinitionRows(int $moduleId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, type, name, label, route_url, api_endpoint, icon_class, version, '
            . 'is_active, has_list, has_grid, has_calendar, has_kanban, has_gantt, '
            . 'default_view, default_create_mode, create_presentation_mode, description, '
            . 'table_name, table_alias, primary_key, special_access '
            . "FROM {$this->tablePrefix}core_module_records WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $moduleId]);
        $modRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($modRow)) {
            return null;
        }

        return [
            'module' => $modRow,
            'sections' => $this->queryRowsByModuleId(
                'SELECT id, name, label, icon_class, sort_order, is_default, is_active '
                . "FROM {$this->tablePrefix}core_section_records WHERE module_id = :id ORDER BY sort_order ASC, id ASC",
                $moduleId
            ),
            'fields' => $this->queryRowsByModuleId(
                'SELECT f.id, f.field_key, f.label, f.uitype_id, f.section_id, f.column_expression, '
                . 'f.is_mandatory, f.is_unique, f.is_sortable, f.is_filterable, f.is_summary, '
                . 'f.is_quick_create, f.is_global_search, f.is_system, f.is_readonly, '
                . 'f.default_value, f.placeholder, f.hidden_views, f.picklist_id, f.relation_module, '
                . 'f.relation_table, f.relation_key, f.relation_label, f.filter_options, '
                . 'f.validation_rules, f.sort_order, u.name AS uitype_name, u.db_type AS sql_type '
                . "FROM {$this->tablePrefix}core_field_records f "
                . "JOIN {$this->tablePrefix}core_uitype_records u ON u.id = f.uitype_id "
                . 'WHERE f.module_id = :id ORDER BY f.sort_order ASC, f.id ASC',
                $moduleId
            ),
            'filters' => $this->queryRowsByModuleId(
                'SELECT id, name, label, icon_class, visible_fields, default_sort, default_order, '
                . "per_page, is_default, scope, conditions FROM {$this->tablePrefix}core_filter_records "
                . 'WHERE module_id = :id ORDER BY is_default DESC, id ASC',
                $moduleId
            ),
            'relations' => $this->queryRowsByModuleId(
                'SELECT r.id, r.name, r.label, r.relation_type, r.target_field_key, r.sort_order, '
                . 'r.visible_fields, r.is_active, m.name AS target_module '
                . "FROM {$this->tablePrefix}core_relation_1m_records r "
                . "JOIN {$this->tablePrefix}core_module_records m ON m.id = r.target_module_id "
                . 'WHERE r.source_module_id = :id ORDER BY r.sort_order ASC, r.id ASC',
                $moduleId
            ),
        ];
    }

    public function existsModuleByNameOrTable(string $moduleName, string $tableName): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->tablePrefix}core_module_records WHERE name = :name OR table_name = :tbl"
        );
        $stmt->execute([':name' => $moduleName, ':tbl' => $tableName]);
        $exists = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();

        return $exists;
    }

    public function findModuleCatalogRow(int $moduleId): ?array
    {
        $chk = $this->pdo->prepare(
            'SELECT id, type, name, table_name, route_url, tier '
            . "FROM {$this->tablePrefix}core_module_records WHERE id = :id LIMIT 1"
        );
        $chk->execute([':id' => $moduleId]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        $chk->closeCursor();

        return is_array($row) ? $row : null;
    }

    public function isTableReferencedByAnotherModule(string $tableName, int $deletedModuleId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->tablePrefix}core_module_records WHERE table_name = :tbl AND id != :id"
        );
        $stmt->execute([':tbl' => $tableName, ':id' => $deletedModuleId]);
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $count > 0;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function queryProfileTable(string $table): array
    {
        $profiles = [];
        $pStmt = $this->pdo->query("SELECT id, name FROM {$table} ORDER BY id ASC");
        if ($pStmt !== false) {
            while ($p = $pStmt->fetch(PDO::FETCH_ASSOC)) {
                $profiles[] = [
                    'id' => (int) $p['id'],
                    'name' => (string) $p['name'],
                ];
            }
        }

        return $profiles;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryRowsByModuleId(string $sql, int $moduleId): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $moduleId]);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
