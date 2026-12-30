<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Application\Service\ModuleAutoRegistrar;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Updater\Service\DeclarativeSchemaSynchronizer;
use App\Core\Updater\Service\MultiTierSchemaExpansionHelper;
use App\Core\Updater\Service\SqlTableDefinitionParser;
use PDO;

/**
 * Discovers canonical built-in module names, system picklist IDs, and expected physical DDL tables from source files.
 */
final readonly class CanonicalCoreCatalogDiscovery
{
    public function __construct(
        private string $projectRoot,
    ) {
    }

    /** @return array<string, true> */
    public function discoverModuleNames(): array
    {
        $names = $this->collectManifestModuleNames();
        foreach ($this->collectProfileModuleSqlFiles() as $sqlFile) {
            foreach ($this->extractSqlModuleNames((string) file_get_contents($sqlFile)) as $modName) {
                $names[$modName] = true;
            }
        }

        return $names;
    }

    /** @return array<int, true> */
    public function discoverSystemPicklistIds(): array
    {
        $ids = [191 => true];
        foreach ($this->collectCanonicalSqlFiles() as $sqlFile) {
            foreach ($this->extractPicklistIdsFromFile($sqlFile) as $id) {
                $ids[$id] = true;
            }
        }

        return $ids;
    }

    /**
     * @param list<array{id: int, name: string, table_name: string, origin?: string}> $liveModules
     * @param array<string, true>                                                     $canonicalModules
     * @return array<string, true>
     */
    public function collectProtectedPhysicalTables(
        PDO $pdo,
        array $liveModules,
        array $canonicalModules,
    ): array {
        $protected = $this->collectExpectedDdlTables($pdo);
        $prefixes = TierRegistry::prefixes($this->projectRoot);
        foreach ($liveModules as $mod) {
            $origin = strtolower(trim((string) ($mod['origin'] ?? 'core')));
            $isActiveOrCustom = in_array($origin, ['custom', 'extension'], true)
                || isset($canonicalModules[$mod['name']]);
            if (!$isActiveOrCustom || $mod['table_name'] === '') {
                continue;
            }
            foreach ($prefixes as $pfx) {
                $tbl = strtolower(TierRegistry::replaceTablePrefix($mod['table_name'], $pfx, $this->projectRoot));
                $protected[$tbl] = true;
            }
        }

        return $protected;
    }

    /** @return array<string, true> */
    private function collectExpectedDdlTables(PDO $pdo): array
    {
        $sync = new DeclarativeSchemaSynchronizer($pdo, $this->projectRoot);
        $files = $sync->collectCanonicalSqlFiles();
        if ($files === []) {
            return [];
        }
        $parser = new SqlTableDefinitionParser(projectRoot: $this->projectRoot);
        $expanded = MultiTierSchemaExpansionHelper::expandAndFilter(
            $parser->parseFiles($files),
            TierRegistry::prefixes($this->projectRoot),
            $this->projectRoot
        );
        $tables = [];
        foreach (array_keys($expanded) as $ddlTable) {
            $tables[strtolower($ddlTable)] = true;
        }

        return $tables;
    }

    /** @return array<string, true> */
    private function collectManifestModuleNames(): array
    {
        $names = [];
        foreach (ModuleAutoRegistrar::collectModuleManifestPaths($this->projectRoot) as $mf) {
            $src = is_file($mf) ? (string) file_get_contents($mf) : '';
            if (preg_match("/'name'\\s*=>\\s*'([a-z0-9_]+)'/i", $src, $m) === 1) {
                $names[strtolower($m[1])] = true;
            }
        }

        return $names;
    }

    /** @return list<string> */
    private function collectProfileModuleSqlFiles(): array
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');

        return array_values(array_filter([
            ...(glob($root . '/profiles/*/sql/05*.sql') ?: []),
            ...(glob($root . '/extensions/*/overlay/sql/*/05*.sql') ?: []),
        ], 'is_file'));
    }

    /** @return list<string> */
    private function extractSqlModuleNames(string $rawSql): array
    {
        if (preg_match_all("/\(\s*\d+\s*,\s*'[a-z_]+'\s*,\s*'([a-z0-9_]+)'/i", $rawSql, $m) < 1) {
            return [];
        }

        return array_map('strtolower', $m[1]);
    }

    /** @return list<string> */
    private function collectCanonicalSqlFiles(): array
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');

        return array_values(array_filter([
            ...(glob($root . '/profiles/*/sql/*.sql') ?: []),
            ...(glob($root . '/src/Core/*/Infrastructure/Sql/*.sql') ?: []),
            ...(glob($root . '/src/Modules/*/Infrastructure/Sql/*.sql') ?: []),
            ...(glob($root . '/src/Modules/*/*/Infrastructure/Sql/*.sql') ?: []),
            ...(glob($root . '/src/Modules/*/*/*/Infrastructure/Sql/*.sql') ?: []),
            ...(glob($root . '/extensions/*/*/sql/*/*.sql') ?: []),
            ...(glob($root . '/extensions/*/src/Modules/*/*/*/Infrastructure/Sql/*.sql') ?: []),
            ...(glob($root . '/extensions/*/src/Modules/*/*/Infrastructure/Sql/*.sql') ?: []),
            ...(glob($root . '/extensions/*/overlay/Modules/*/*/*/Infrastructure/Sql/*.sql') ?: []),
        ], 'is_file'));
    }

    /** @return list<int> */
    private function extractPicklistIdsFromFile(string $sqlFile): array
    {
        $raw = (string) file_get_contents($sqlFile);
        if (stripos($raw, 'core_picklist_records') === false) {
            return [];
        }
        $ids = [];
        foreach (SqlStatementSplitter::split(SqlStatementSplitter::cleanComments($raw)) as $st) {
            $isInsert = preg_match('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+`?\w+_core_picklist_records`?/i', $st) === 1;
            if ($isInsert && preg_match_all('/\(\s*(\d+)\s*,/', $st, $pm) > 0) {
                array_push($ids, ...array_map('intval', $pm[1]));
            }
        }

        return $ids;
    }
}
