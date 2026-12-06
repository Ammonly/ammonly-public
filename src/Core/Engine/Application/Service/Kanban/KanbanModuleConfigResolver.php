<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\Support\FieldUiConfiguration;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * Resolves module configuration, physical table names, and status column keys for Kanban
 * strictly within the active tier (zero cross-tier `c_mod_*` fallback).
 *
 * @package App\Core\Engine\Application\Service\Kanban
 */
final readonly class KanbanModuleConfigResolver
{

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolved = $tablePrefix !== null && TierRegistry::isValidPrefix(trim($tablePrefix))
            ? trim($tablePrefix)
            : trim((new TierPrefixResolver())->resolvePrefix());
        $this->tablePrefix = TierRegistry::isValidPrefix($resolved) ? $resolved : AppTier::panel()->prefix();
    }

    /**
     * Resolves status configuration and table schema for module strictly in the active tier.
     *
     * @param string $module Module machine name.
     * @return array<string, mixed>|null
     */
    public function resolveModuleConfig(string $module): ?array
    {
        $table = $this->resolveTable('core_module_records');
        try {
            $cols = SqlModuleCatalogReader::isRealDriver($this->pdo)
                ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
                : [];
            $select = '`id`, `name`, `table_name`, `kanban_field_name`, `has_kanban`';
            if (isset($cols['kanban_config_json'])) {
                $select .= ', `kanban_config_json`';
            }
            $safeTable = SqlIdentifierValidator::quote($table);
            $sql = "SELECT {$select} FROM {$safeTable} WHERE `name` = :mod AND `is_active` = 1 LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':mod' => $module]);
            $modRow = $stmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($modRow)) {
                $hasKanban = isset($modRow['has_kanban']) ? (int) $modRow['has_kanban'] : 1;
                if ($hasKanban === 0) {
                    return null;
                }

                return $this->buildConfigFromModuleRow($modRow, $module);
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return $this->resolveDefaultModuleConfig($module);
    }

    /**
     * Builds module configuration from database module row and field metadata.
     *
     * @param array<string, mixed> $modRow Database row from `{$prefix}core_module_records`.
     * @param string               $module Module name.
     * @return array<string, mixed>|null
     */
    public function buildConfigFromModuleRow(array $modRow, string $module): ?array
    {
        $moduleId = (int) $modRow['id'];
        $tableName = trim((string) ($modRow['table_name'] ?? ''));
        $kanbanCfg = $this->decodeKanbanConfig($modRow['kanban_config_json'] ?? null);
        $default = $this->getDefaultConfig($module);

        $panelPrefix = AppTier::panel()->prefix();
        if (
            $tableName !== ''
            && $this->tablePrefix !== $panelPrefix
            && !str_starts_with($tableName, $this->tablePrefix)
        ) {
            return null;
        }

        $statusCol = trim((string) ($modRow['kanban_field_name'] ?? ''));
        if ($statusCol === '') {
            $statusCol = (string) ($kanbanCfg['status_col'] ?? $default['status_col'] ?? 'status');
        }

        $picklistId = $this->resolvePicklistId($moduleId, $statusCol, $kanbanCfg, $default);
        if ($picklistId === 0) {
            return null;
        }

        $cfgNameCol = is_string($kanbanCfg['name_col'] ?? null) ? trim($kanbanCfg['name_col']) : '';
        $nameCol = $cfgNameCol !== ''
            ? $cfgNameCol
            : ($default['name_col'] ?? $this->detectNameColumn($moduleId));
        $fallbackTable = ($default !== null && $default['table'] !== '')
            ? TierRegistry::replaceTablePrefix($default['table'], $this->tablePrefix)
            : '';
        $cfgCodeField = is_string($kanbanCfg['code_field'] ?? null) ? trim($kanbanCfg['code_field']) : '';

        return [
            'table'         => $tableName !== '' ? $tableName : $fallbackTable,
            'status_col'    => $statusCol,
            'name_col'      => $nameCol,
            'code_field'    => $cfgCodeField,
            'picklist_id'   => $picklistId,
            'mod_id'        => $moduleId,
            'kanban_config' => $kanbanCfg,
        ];
    }

    /**
     * @param array<string, mixed>      $kanbanCfg
     * @param array<string, mixed>|null $default
     */
    private function resolvePicklistId(int $moduleId, string $statusCol, array $kanbanCfg, ?array $default): int
    {
        $picklistId = SqlModuleCatalogReader::queryFieldPicklistId(
            $this->pdo,
            $this->resolveTable('core_field_records'),
            $moduleId,
            $statusCol
        );
        if ($picklistId === 0 && is_numeric($kanbanCfg['picklist_id'] ?? null)) {
            $picklistId = (int) $kanbanCfg['picklist_id'];
        }

        return $picklistId > 0 ? $picklistId : (int) ($default['picklist_id'] ?? 0);
    }

    /** Detects primary title field key for a module in the active tier. */
    public function detectNameColumn(int $moduleId): string
    {
        return SqlModuleCatalogReader::detectModuleNameColumn(
            $this->pdo,
            $this->resolveTable('core_field_records'),
            $moduleId,
            (new FieldUiConfiguration())->titleFieldKeys()
        );
    }

    /** @return array<string, mixed> */
    private function decodeKanbanConfig(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array{table: string, status_col: string, name_col: string, picklist_id: int, mod_id: int}|null
     */
    private function getDefaultConfig(string $module): ?array
    {
        $boot = BootstrapModuleCatalogConfig::load();
        $map = is_array($boot['kanban_defaults'] ?? null) ? $boot['kanban_defaults'] : [];
        $entry = $map[$module] ?? null;
        if (!is_array($entry)) {
            return null;
        }

        return [
            'table'       => (string) ($entry['table'] ?? ''),
            'status_col'  => (string) ($entry['status_col'] ?? 'status'),
            'name_col'    => (string) ($entry['name_col'] ?? 'name'),
            'picklist_id' => (int) ($entry['picklist_id'] ?? 0),
            'mod_id'      => (int) ($entry['mod_id'] ?? 0),
        ];
    }

    /**
     * Strictly resolves default Kanban config within `$this->tablePrefix`; never falls back to cross-tier `c_mod_*`.
     *
     * @return array{table: string, status_col: string, name_col: string, picklist_id: int, mod_id: int}|null
     */
    private function resolveDefaultModuleConfig(string $module): ?array
    {
        $default = $this->getDefaultConfig($module);
        if ($default === null || $default['table'] === '') {
            return null;
        }

        $tierTable = TierRegistry::replaceTablePrefix($default['table'], $this->tablePrefix);
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $tierTable) === []) {
            return null;
        }
        $default['table'] = $tierTable;

        return $default;
    }

    private function resolveTable(string $suffix): string
    {
        return $this->tablePrefix . $suffix;
    }
}
