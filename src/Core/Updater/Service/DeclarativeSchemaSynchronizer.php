<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Dto\SchemaDriftItemDto;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Exception;
use PDO;

/**
 * Declarative database schema inspector and self-healing engine.
 *
 * @phpstan-import-type ParsedTable from SqlTableDefinitionParser
 * @phpstan-import-type ParsedColumn from SqlTableDefinitionParser
 * @phpstan-import-type ParsedIndex from SqlTableDefinitionParser
 * @package App\Core\Updater\Service
 */
final class DeclarativeSchemaSynchronizer
{
    private const array TIER_PREFIXES = ['p_', 'h_', 'c_', 's_'];

    private const array SHARED_MULTI_TIER_SUFFIXES = [
        'core_module_records', 'core_section_records', 'core_field_records', 'core_filter_records',
        'core_prefix_records', 'core_prefix_series_counters', 'core_relation_grid_records',
        'core_relation_record_widget_records',
        'core_relation_1m_records', 'core_relation_mm_records', 'core_menu_records', 'core_tiers',
        'core_settings_records', 'core_picklist_records', 'core_picklist_value_records', 'core_tag_records',
        'core_tag_value_records', 'core_uitype_records', 'core_widget_records', 'core_record_widget_records',
        'core_record_view_records', 'core_action_records', 'mod_access_records', 'core_access_modules',
        'core_access_rules', 'mod_cron_records', 'mod_integrations_records', 'mod_mail_template_records',
        'core_view_template_records', 'core_language_records', 'core_language_associations',
        'core_system_requirements', 'core_system_version', 'core_api_methods', 'core_tier_api_methods',
        'core_layout_records', 'core_layout_assignments', 'core_data_mapping_records', 'mod_currencies_records',
        'mod_discounts_records', 'mod_tax_rates_records', 'mod_tax_groups_records', 'mod_tax_group_items',
        'mod_tax_rules_records', 'mod_pdf_template_records', 'mod_workflows_records', 'mod_checklist_records',
        'rel_checklist_records', 'core_inventory_field_records',
        'core_record_shared_emails', 'core_sharing_field_policies', 'core_external_id_map',
    ];

    private readonly SchemaDriverIntrospector $introspector;

    /** @param list<string>|null $explicitSqlFiles Optional explicit list of SQL files to inspect. */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $projectRoot,
        private readonly SqlTableDefinitionParser $parser = new SqlTableDefinitionParser(),
        private readonly ?array $explicitSqlFiles = null
    ) {
        $this->introspector = new SchemaDriverIntrospector($this->pdo, $this->parser);
    }

    /** @return list<string> */
    public function collectCanonicalSqlFiles(): array
    {
        return $this->discoverCanonicalSqlFiles();
    }

    /** @return list<string> */
    public function discoverCanonicalSqlFiles(): array
    {
        if ($this->explicitSqlFiles !== null) {
            return $this->explicitSqlFiles;
        }

        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $basePatterns = [
            $root . '/profiles/*/sql/01_*.sql',
            $root . '/profiles/*/sql/*schema*.sql',
            $root . '/src/Core/*/Infrastructure/Sql/*.sql',
            $root . '/extensions/*/overlay/sql/*/01_*.sql',
            $root . '/extensions/*/overlay/sql/*/*schema*.sql',
        ];
        $modulePatterns = [
            $root . '/src/Modules/*/Infrastructure/Sql/*.sql',
            $root . '/src/Modules/*/*/Infrastructure/Sql/*.sql',
            $root . '/src/Modules/*/*/*/Infrastructure/Sql/*.sql',
            $root . '/extensions/*/src/Modules/*/Infrastructure/Sql/*.sql',
            $root . '/extensions/*/src/Modules/*/*/Infrastructure/Sql/*.sql',
            $root . '/extensions/*/overlay/Modules/*/Infrastructure/Sql/*.sql',
            $root . '/extensions/*/overlay/Modules/*/*/Infrastructure/Sql/*.sql',
        ];

        $discovered = [];
        foreach ($basePatterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                $discovered[$file] = true;
            }
        }
        foreach ($modulePatterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                if ($this->isModuleDdlFile($file)) {
                    $discovered[$file] = true;
                }
            }
        }

        $files = array_keys($discovered);
        sort($files);

        return $files;
    }

    private function isModuleDdlFile(string $filePath): bool
    {
        if (str_contains(strtolower(basename($filePath)), 'schema')) {
            return true;
        }
        if (is_link($filePath) || !is_file($filePath) || !is_readable($filePath)) {
            return false;
        }

        $contents = AtomicFileWriter::invokeFilesystem(static fn (): string|false => file_get_contents($filePath));

        return is_string($contents) && stripos($contents, 'CREATE TABLE') !== false;
    }

    /** @return list<SchemaDriftItemDto> */
    public function check(): array
    {
        return $this->computeDrift($this->loadExpectedTables());
    }

    /** @return array{applied: int, failed: int, items: list<SchemaDriftItemDto>} */
    public function fix(): array
    {
        $expectedTables = $this->loadExpectedTables();
        $pendingItems = $this->computeDrift($expectedTables);
        $driver = $this->introspector->getDriverName();
        [$applied, $failed, $results] = [0, 0, []];

        foreach ($pendingItems as $item) {
            try {
                $this->pdo->exec($this->introspector->adaptDdlForDriver($item->fixSql, $driver, $expectedTables));
                $results[] = $item->withStatus(SchemaDriftItemDto::STATUS_APPLIED);
                $applied++;
            } catch (Exception $e) {
                $results[] = $item->withStatus(SchemaDriftItemDto::STATUS_FAILED, $e->getMessage());
                $failed++;
            }
        }

        return ['applied' => $applied, 'failed' => $failed, 'items' => $results];
    }

    /** @return array<string, ParsedTable> */
    private function loadExpectedTables(): array
    {
        $activePrefixes = $this->resolveActiveTierPrefixes();
        $expanded = $this->expandMultiTierTables(
            $this->parser->parseFiles($this->discoverCanonicalSqlFiles()),
            $activePrefixes
        );

        return $this->filterTablesToActivePrefixes($expanded, $activePrefixes);
    }

    /** @return list<string> */
    private function resolveActiveTierPrefixes(): array
    {
        if ($this->explicitSqlFiles !== null) {
            return self::TIER_PREFIXES;
        }
        $fromInstalled = $this->readInstalledFilePrefixes();
        if ($fromInstalled !== []) {
            return $fromInstalled;
        }
        $this->introspector->resetCache();
        $live = $this->introspector->fetchLiveTables($this->introspector->getDriverName());
        $detected = [];
        foreach (self::TIER_PREFIXES as $pfx) {
            if (isset($live[$pfx . 'core_module_records']) || isset($live[$pfx . 'core_users'])) {
                $detected[] = $pfx;
            }
        }

        return $detected !== [] ? $detected : self::TIER_PREFIXES;
    }

    /** @return list<string> */
    private function readInstalledFilePrefixes(): array
    {
        $file = InstanceConfigPaths::installedFile($this->projectRoot);
        $loaded = (is_file($file) && is_readable($file)) ? (static fn(string $p): mixed => include $p)($file) : null;
        if (!is_array($loaded)) {
            return [];
        }
        $rawTiers = $loaded['installed_tiers'] ?? $loaded['installed_profiles'] ?? null;
        $candidates = [];
        if (is_array($rawTiers) && $rawTiers !== []) {
            $candidates = $rawTiers;
        } elseif (is_string($loaded['profile'] ?? null)) {
            $candidates = [$loaded['profile']];
        }
        $prefixes = [];
        foreach ($candidates as $name) {
            $tier = is_string($name) ? AppTier::tryFromProfile(trim($name)) : null;
            if ($tier !== null) {
                $prefixes[] = $tier->prefix();
            }
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * @param array<string, ParsedTable> $tables
     * @param list<string> $activePrefixes
     * @return array<string, ParsedTable>
     */
    private function filterTablesToActivePrefixes(array $tables, array $activePrefixes): array
    {
        if (count($activePrefixes) === count(self::TIER_PREFIXES)) {
            return $tables;
        }
        $allowed = array_fill_keys($activePrefixes, true);
        $filtered = [];
        foreach ($tables as $name => $def) {
            if (!preg_match('/^(p_|h_|c_|s_)/', $name, $m) || isset($allowed[$m[1]])) {
                $filtered[$name] = $def;
            }
        }

        return $filtered;
    }

    /**
     * @param array<string, ParsedTable> $expectedTables
     * @return list<SchemaDriftItemDto>
     */
    private function computeDrift(array $expectedTables): array
    {
        $this->introspector->resetCache();
        if ($expectedTables === []) {
            return [];
        }

        $driver = $this->introspector->getDriverName();
        $liveTables = $this->introspector->fetchLiveTables($driver);
        $driftItems = [];

        foreach ($expectedTables as $tableName => $tableDef) {
            if (!isset($liveTables[$tableName])) {
                $driftItems[] = new SchemaDriftItemDto(
                    SchemaDriftItemDto::OP_CREATE_TABLE,
                    $tableName,
                    $tableName,
                    'TABLE ' . $tableName,
                    null,
                    $tableDef['create_sql']
                );
                continue;
            }
            array_push($driftItems, ...$this->compareTableColumns($tableName, $tableDef['columns'], $driver));
            array_push($driftItems, ...$this->compareTableIndexes($tableName, $tableDef['indexes'], $driver));
        }

        return $driftItems;
    }

    /**
     * @param array<string, ParsedTable> $tables
     * @param list<string> $activePrefixes
     * @return array<string, ParsedTable>
     */
    private function expandMultiTierTables(array $tables, array $activePrefixes = self::TIER_PREFIXES): array
    {
        $sharedSet = array_fill_keys(self::SHARED_MULTI_TIER_SUFFIXES, true);
        $allowedSet = array_fill_keys($activePrefixes, true);
        foreach (array_keys($tables) as $tableName) {
            if (!preg_match('/^(p_|h_|c_|s_)(.+)$/', $tableName, $m) || !isset($sharedSet[$m[2]])) {
                continue;
            }
            $src = $tables[$tableName];
            $srcIsActive = isset($allowedSet[$m[1]]);
            foreach ($activePrefixes as $prefix) {
                $tierTable = $prefix . $m[2];
                if (isset($tables[$tierTable])) {
                    continue;
                }
                $clonedIndexes = [];
                foreach ($src['indexes'] as $idxName => $idxData) {
                    $idxData['add_sql'] = str_replace(
                        '`' . $tableName . '`',
                        '`' . $tierTable . '`',
                        $idxData['add_sql']
                    );
                    $clonedIndexes[$idxName] = $idxData;
                }
                $createSql = $srcIsActive
                    ? sprintf('CREATE TABLE IF NOT EXISTS `%s` LIKE `%s`;', $tierTable, $tableName)
                    : str_replace('`' . $tableName . '`', '`' . $tierTable . '`', $src['create_sql']);
                $tables[$tierTable] = [
                    'table_name' => $tierTable,
                    'create_sql' => $createSql,
                    'columns'    => $src['columns'],
                    'indexes'    => $clonedIndexes,
                ];
            }
        }

        return $tables;
    }

    /**
     * @param array<string, ParsedColumn> $expectedCols
     * @return list<SchemaDriftItemDto>
     */
    private function compareTableColumns(string $tableName, array $expectedCols, string $driver): array
    {
        $liveCols = $this->introspector->fetchLiveColumns($tableName, $driver);
        $drifts = [];

        foreach ($expectedCols as $colName => $colDef) {
            $raw = $colDef['raw_definition'];
            if (!isset($liveCols[$colName])) {
                $fixSql = sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s;', $tableName, $colName, $raw);
                $drifts[] = new SchemaDriftItemDto(
                    SchemaDriftItemDto::OP_ADD_COLUMN,
                    $tableName,
                    $colName,
                    $raw,
                    null,
                    $fixSql
                );
                continue;
            }
            $liveCol = $liveCols[$colName];
            if ($driver !== 'sqlite' && !$this->areColumnTypesEquivalent($tableName, $colName, $colDef, $liveCol)) {
                $fixSql = sprintf('ALTER TABLE `%s` MODIFY COLUMN `%s` %s;', $tableName, $colName, $raw);
                $drifts[] = new SchemaDriftItemDto(
                    SchemaDriftItemDto::OP_MODIFY_COLUMN,
                    $tableName,
                    $colName,
                    $colDef['normalized_type'],
                    $liveCol['normalized_type'],
                    $fixSql
                );
            }
        }

        return $drifts;
    }

    /**
     * @param ParsedColumn $colDef
     * @param array{normalized_type: string, nullable: bool} $liveCol
     */
    private function areColumnTypesEquivalent(string $tableName, string $colName, array $colDef, array $liveCol): bool
    {
        if ($liveCol['normalized_type'] === $colDef['normalized_type']) {
            return true;
        }
        $expectedIsJson = $colDef['normalized_type'] === 'JSON' || (
            $colDef['normalized_type'] === 'LONGTEXT'
            && preg_match('/\bjson_valid\s*\(/i', $colDef['raw_definition']) === 1
        );
        if (!$expectedIsJson) {
            return false;
        }

        return $liveCol['normalized_type'] === 'JSON'
            || (
                $liveCol['normalized_type'] === 'LONGTEXT'
                && $this->introspector->hasLiveJsonValidConstraint($tableName, $colName)
            );
    }

    /**
     * @param array<string, ParsedIndex> $expectedIndexes
     * @return list<SchemaDriftItemDto>
     */
    private function compareTableIndexes(string $tableName, array $expectedIndexes, string $driver): array
    {
        $liveIndexes = $this->introspector->fetchLiveIndexes($tableName, $driver);
        $drifts = [];
        foreach ($expectedIndexes as $idxName => $idxDef) {
            if (!isset($liveIndexes[$idxName])) {
                $drifts[] = new SchemaDriftItemDto(
                    SchemaDriftItemDto::OP_ADD_INDEX,
                    $tableName,
                    $idxName,
                    implode(',', $idxDef['columns']),
                    null,
                    $idxDef['add_sql']
                );
            }
        }

        return $drifts;
    }
}
