<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Updater\Dto\SchemaDriftItemDto;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Exception;
use PDO;

/**
 * Declarative database schema inspector and self-healing engine.
 * @phpstan-import-type ParsedTable from SqlTableDefinitionParser
 */
final class DeclarativeSchemaSynchronizer
{
    private readonly SqlTableDefinitionParser $parser;
    private readonly SchemaDriverIntrospector $introspector;
    private readonly SchemaColumnAndIndexDriftComparator $comparator;
    private readonly SchemaConstraintDriftComparator $constraintComparator;

    /** @param list<string>|null $explicitSqlFiles Optional explicit list of SQL files to inspect. */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $projectRoot,
        ?SqlTableDefinitionParser $parser = null,
        private readonly ?array $explicitSqlFiles = null
    ) {
        $this->parser = $parser ?? new SqlTableDefinitionParser(projectRoot: $this->projectRoot);
        $this->introspector = new SchemaDriverIntrospector($this->pdo, $this->parser);
        $this->comparator = new SchemaColumnAndIndexDriftComparator($this->introspector);
        $this->constraintComparator = new SchemaConstraintDriftComparator($this->pdo, $this->introspector);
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
        ];
        $modulePatterns = [
            $root . '/src/Modules/*/Infrastructure/Sql/*.sql',
            $root . '/src/Modules/*/*/Infrastructure/Sql/*.sql',
            $root . '/src/Modules/*/*/*/Infrastructure/Sql/*.sql',
        ];

        $discovered = [];
        $this->appendMatchingGlobFiles(
            $basePatterns, static fn(string $f): bool => !is_link($f) && is_file($f), $discovered
        );
        $this->appendMatchingGlobFiles($modulePatterns, ExtensionSqlDiscovery::isDdlSqlFile(...), $discovered);
        foreach (ExtensionSqlDiscovery::discoverExtensionDdlFiles($root, $this->resolveActiveTierNames($root)) as $ef) {
            $discovered[$ef] = true;
        }
        $files = array_keys($discovered);
        sort($files);

        return $files;
    }

    /** @param list<string> $patterns @param callable(string): bool $filter @param array<string, true> $discovered */
    private function appendMatchingGlobFiles(array $patterns, callable $filter, array &$discovered): void
    {
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                if ($filter($file)) {
                    $discovered[$file] = true;
                }
            }
        }
    }

    /** @param list<string> $additionalPrefixes @return list<SchemaDriftItemDto> */
    public function check(array $additionalPrefixes = []): array
    {
        return $this->computeDrift($this->loadExpectedTables($additionalPrefixes));
    }

    /**
     * @param list<string> $additionalPrefixes
     * @return array{applied: int, failed: int, items: list<SchemaDriftItemDto>}
     */
    public function fix(array $additionalPrefixes = []): array
    {
        $expectedTables = $this->loadExpectedTables($additionalPrefixes);
        $pendingItems = $this->computeDrift($expectedTables);
        $driver = $this->introspector->getDriverName();
        $transitions = new EphemeralUpgradeTransitionRunner($this->projectRoot);

        $preIndexItems = array_values(array_filter(
            $pendingItems,
            static fn(SchemaDriftItemDto $i): bool => !in_array(
                $i->operation,
                [SchemaDriftItemDto::OP_ADD_INDEX, SchemaDriftItemDto::OP_ADD_CONSTRAINT],
                true
            )
        ));

        [$applied1, $failed1, $res1] = $this->executeDriftBatch($preIndexItems, $driver, $expectedTables);
        $transitions->runBeforeSchemaIndexes($this->pdo, $this->introspector, $driver);
        $this->introspector->resetCache();
        $postColumnDrift = $this->computeDrift($expectedTables);
        $rawIndexItems = array_values(array_filter(
            $postColumnDrift,
            static fn(SchemaDriftItemDto $i): bool => $i->operation === SchemaDriftItemDto::OP_ADD_INDEX
        ));
        [$safeIndexItems, $blockedIndexItems] = $this->partitionSafeIndexDrifts(
            $rawIndexItems, $expectedTables, $driver
        );
        [$applied2, $failed2, $res2] = $this->executeDriftBatch($safeIndexItems, $driver, $expectedTables);
        $failed2 += count($blockedIndexItems);
        $res2 = [...$res2, ...$blockedIndexItems];
        $constraintItems = $this->filterSafeConstraintDrifts($postColumnDrift, $expectedTables, $driver);
        [$applied3, $failed3, $res3] = $this->executeDriftBatch($constraintItems, $driver, $expectedTables);
        $allItems = [...$res1, ...$res2, ...$res3];
        if ($failed1 === 0 && $failed2 === 0 && $failed3 === 0) {
            $transitions->runAfterSchemaSync($this->pdo, $this->introspector, $driver);
            $this->introspector->resetCache();
            $liveTables = $this->introspector->fetchLiveTables($driver);
            (new MetadataAutoIncrementFloorReconciler($this->pdo))->reconcile($liveTables, $driver);
        }
        $this->introspector->resetCache();
        \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::resetCache();

        return [
            'applied' => $applied1 + $applied2 + $applied3,
            'failed'  => $failed1 + $failed2 + $failed3,
            'items'   => $allItems,
        ];
    }

    /**
     * @param list<SchemaDriftItemDto>   $indexItems
     * @param array<string, ParsedTable> $expectedTables
     * @return array{0: list<SchemaDriftItemDto>, 1: list<SchemaDriftItemDto>}
     */
    private function partitionSafeIndexDrifts(array $indexItems, array $expectedTables, string $driver): array
    {
        $safe = [];
        $blocked = [];
        foreach ($indexItems as $item) {
            $idxDef = $expectedTables[$item->tableName]['indexes'][$item->targetName] ?? null;
            $reason = (is_array($idxDef) && ($idxDef['unique'] ?? false) === true)
                ? $this->detectUniqueIndexDuplicateReason($item->tableName, $item->targetName, $idxDef, $driver)
                : null;
            if ($reason !== null) {
                $blocked[] = $item->withStatus(SchemaDriftItemDto::STATUS_FAILED, $reason);
            } else {
                $safe[] = $item;
            }
        }

        return [$safe, $blocked];
    }

    /** @param array<string, mixed> $idxDef */
    private function detectUniqueIndexDuplicateReason(
        string $tableName, string $indexName, array $idxDef, string $driver,
    ): ?string {
        $cleanCols = $this->resolveExistingUniqueIndexColumns($tableName, $idxDef, $driver);
        if ($cleanCols === []) {
            return null;
        }
        $qTbl = SqlIdentifierValidator::quote($tableName);
        $quotedCols = array_map(SqlIdentifierValidator::quote(...), $cleanCols);
        $nonNull = implode(' AND ', array_map(static fn(string $q): string => "{$q} IS NOT NULL", $quotedCols));
        $groupSql = implode(', ', $quotedCols);
        $hasDup = false;
        try {
            $stmt = $this->pdo->query(
                "SELECT 1 FROM {$qTbl} WHERE {$nonNull} GROUP BY {$groupSql} HAVING COUNT(*) > 1 LIMIT 1"
            );
            $hasDup = $stmt !== false && $stmt->fetchColumn() !== false;
        } catch (Exception $e) {
            error_log('[DeclarativeSchemaSynchronizer] Unique precheck skipped: ' . $e->getMessage());
        }

        return $hasDup
            ? sprintf(
                'Cannot create unique index "%s" on "%s": duplicate non-null values exist in (%s).',
                $indexName, $tableName, implode(', ', $cleanCols)
            )
            : null;
    }

    /** @param array<string, mixed> $idxDef @return list<string> */
    private function resolveExistingUniqueIndexColumns(string $tableName, array $idxDef, string $driver): array
    {
        $rawCols = is_array($idxDef['columns'] ?? null) ? $idxDef['columns'] : [];
        $liveCols = $this->introspector->fetchLiveColumns($tableName, $driver);
        $cleanCols = [];
        foreach ($rawCols as $colSpec) {
            $col = trim((string) preg_replace('/\(.*\)$/', '', trim((string) $colSpec)), '` ');
            if ($col === '' || !isset($liveCols[$col])) {
                return [];
            }
            $cleanCols[] = $col;
        }

        return $cleanCols;
    }

    /**
     * @param list<SchemaDriftItemDto>   $driftItems
     * @param array<string, ParsedTable> $expectedTables
     * @return list<SchemaDriftItemDto>
     */
    private function filterSafeConstraintDrifts(array $driftItems, array $expectedTables, string $driver): array
    {
        $safe = [];
        foreach ($driftItems as $item) {
            if ($item->operation !== SchemaDriftItemDto::OP_ADD_CONSTRAINT) {
                continue;
            }
            $def = $expectedTables[$item->tableName]['constraints'][$item->targetName] ?? null;
            if ($this->constraintComparator->canSafelyApplyConstraint($item->tableName, $def, $driver)) {
                $safe[] = $item;
            }
        }

        return $safe;
    }

    /**
     * @param list<SchemaDriftItemDto>   $items
     * @param array<string, ParsedTable> $expectedTables
     * @return array{0: int, 1: int, 2: list<SchemaDriftItemDto>}
     */
    private function executeDriftBatch(array $items, string $driver, array $expectedTables): array
    {
        [$applied, $results, $pending] = [0, [], $items];
        while ($pending !== []) {
            [$nextPending, $appliedInPass, $lastErrors] = [[], 0, []];
            foreach ($pending as $idx => $item) {
                try {
                    $this->pdo->exec($this->introspector->adaptDdlForDriver($item->fixSql, $driver, $expectedTables));
                    $results[] = $item->withStatus(SchemaDriftItemDto::STATUS_APPLIED);
                    $applied++;
                    $appliedInPass++;
                } catch (Exception $e) {
                    $nextPending[$idx] = $item;
                    $lastErrors[$idx] = $e->getMessage();
                }
            }
            if ($appliedInPass === 0) {
                foreach ($nextPending as $idx => $failedItem) {
                    $results[] = $failedItem->withStatus(SchemaDriftItemDto::STATUS_FAILED, $lastErrors[$idx]);
                }
                return [$applied, count($nextPending), $results];
            }
            $pending = array_values($nextPending);
        }

        return [$applied, 0, $results];
    }

    /** @param list<string> $additionalPrefixes @return array<string, ParsedTable> */
    private function loadExpectedTables(array $additionalPrefixes = []): array
    {
        return MultiTierSchemaExpansionHelper::expandAndFilter(
            $this->parser->parseFiles($this->discoverCanonicalSqlFiles()),
            $this->resolveActiveTierPrefixes($additionalPrefixes),
            $this->projectRoot
        );
    }

    /** @return list<string> */
    private function resolveActiveTierNames(string $root): array
    {
        $names = [];
        foreach ($this->resolveActiveTierPrefixes() as $prefix) {
            $desc = TierRegistry::findByPrefix($prefix, $root);
            if ($desc !== null) {
                $names[] = $desc->name;
            }
        }

        return array_values(array_unique($names));
    }

    /** @param list<string> $additionalPrefixes @return list<string> */
    private function resolveActiveTierPrefixes(array $additionalPrefixes = []): array
    {
        $allTierPrefixes = TierRegistry::prefixes($this->projectRoot);
        if ($this->explicitSqlFiles !== null) {
            return $allTierPrefixes;
        }
        $extra = array_values(array_filter(
            array_map(static fn(string $p): string => rtrim(strtolower(trim($p)), '_') . '_', $additionalPrefixes),
            static fn(string $p): bool => $p !== '_'
        ));
        $fromInstalled = $this->readInstalledFilePrefixes();
        $this->introspector->resetCache();
        $live = $this->introspector->fetchLiveTables($this->introspector->getDriverName());
        $detected = [];
        foreach ($allTierPrefixes as $pfx) {
            if (isset($live[$pfx . 'core_module_records']) || isset($live[$pfx . 'mod_users_records'])) {
                $detected[] = $pfx;
            }
        }
        if ($fromInstalled !== []) {
            $scoped = $detected !== [] ? array_values(array_intersect($fromInstalled, $detected)) : $fromInstalled;
            $base = $scoped !== [] ? $scoped : $detected;

            return array_values(array_unique([...$base, ...$extra]));
        }

        return $detected !== [] ? array_values(array_unique([...$detected, ...$extra])) : $allTierPrefixes;
    }

    /** @return list<string> */
    private function readInstalledFilePrefixes(): array
    {
        $file = InstanceConfigPaths::installedFile($this->projectRoot);
        $loaded = (is_file($file) && is_readable($file)) ? (static fn(string $p): mixed => include $p)($file) : null;
        $rawTiers = is_array($loaded) ? ($loaded['installed_tiers'] ?? $loaded['installed_profiles'] ?? null) : null;
        $candidates = is_array($rawTiers) ? $rawTiers : [];
        $prefixes = [];
        foreach ($candidates as $name) {
            $desc = is_string($name) ? TierRegistry::descriptor(trim($name), $this->projectRoot) : null;
            if ($desc !== null) {
                $prefixes[] = $desc->prefix;
            }
        }

        return array_values(array_unique($prefixes));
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
            array_push(
                $driftItems,
                ...$this->comparator->compareTableColumns($tableName, $tableDef['columns'], $driver),
                ...$this->comparator->compareTableIndexes($tableName, $tableDef['indexes'], $driver),
                ...$this->constraintComparator->compareTableConstraints(
                    $tableName,
                    $tableDef['constraints'] ?? [],
                    $driver,
                    $liveTables
                )
            );
        }

        return $driftItems;
    }
}
