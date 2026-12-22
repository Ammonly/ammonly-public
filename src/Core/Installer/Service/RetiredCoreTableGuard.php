<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Updater\Service\ExtensionSqlDiscovery;
use App\Core\Updater\Service\MultiTierSchemaExpansionHelper;
use App\Core\Updater\Service\SqlTableDefinitionParser;
use PDO;
use PDOException;

/**
 * Generic safety guard for retired `{prefix}core_*` engine tables absent from the canonical DDL schema.
 *
 * Verified-empty retired `{prefix}core_*` tables are dropped cleanly (in FK-safe multi-pass order),
 * while non-empty retired tables are preserved untouched and reported to the operator.
 */
final readonly class RetiredCoreTableGuard
{
    public function __construct(
        private PDO $pdo,
        private string $projectRoot,
    ) {
    }

    /**
     * @param array<string, bool> $existingTables Lowercase map of live tables.
     * @param list<string>|null   $preservedTables Output list of preserved non-empty retired tables.
     */
    public function reconcileTier(string $prefix, array $existingTables, ?array &$preservedTables = null): int
    {
        if ($this->pdo->inTransaction()) {
            return 0;
        }
        $safePrefix = strtolower(SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix'));
        $candidates = $this->findRetiredCandidates($safePrefix, $existingTables);
        if ($candidates === []) {
            return 0;
        }

        [$emptyTables, $keptTables] = $this->partitionEmptyAndPopulatedTables($candidates);
        [$dropped, $failedDrops] = $this->dropEmptyTablesInPasses($emptyTables);
        $allKept = array_values(array_unique([...$keptTables, ...$failedDrops]));
        sort($allKept);

        if ($preservedTables !== null && $allKept !== []) {
            $preservedTables = array_values(array_unique([...$preservedTables, ...$allKept]));
        }

        return $dropped;
    }

    /**
     * @param array<string, bool> $existingTables
     * @return list<string>
     */
    private function findRetiredCandidates(string $safePrefix, array $existingTables): array
    {
        $expectedCoreTables = $this->discoverExpectedCoreTables($safePrefix);
        if ($expectedCoreTables === []) {
            return [];
        }
        $corePrefix = $safePrefix . 'core_';
        $candidates = [];
        foreach (array_keys($existingTables) as $table) {
            $lower = strtolower($table);
            if (str_starts_with($lower, $corePrefix) && !isset($expectedCoreTables[$lower])) {
                $candidates[] = $lower;
            }
        }

        return $candidates;
    }

    /** @return array<string, true> */
    private function discoverExpectedCoreTables(string $prefix): array
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $engineRoot = str_replace('\\', '/', dirname(__DIR__, 4));
        $roots = array_values(array_unique(array_filter([$engineRoot, $root])));
        $files = [];
        foreach ($roots as $ddlRoot) {
            $modCandidates = [
                ...(glob($ddlRoot . '/src/Modules/*/Infrastructure/Sql/*.sql') ?: []),
                ...(glob($ddlRoot . '/src/Modules/*/*/Infrastructure/Sql/*.sql') ?: []),
                ...(glob($ddlRoot . '/src/Modules/*/*/*/Infrastructure/Sql/*.sql') ?: []),
            ];
            array_push(
                $files,
                ...(glob($ddlRoot . '/profiles/*/sql/01_*.sql') ?: []),
                ...(glob($ddlRoot . '/profiles/*/sql/*schema*.sql') ?: []),
                ...(glob($ddlRoot . '/src/Core/*/Infrastructure/Sql/*.sql') ?: []),
                ...array_values(array_filter($modCandidates, ExtensionSqlDiscovery::isDdlSqlFile(...)))
            );
        }
        array_push(
            $files,
            ...ExtensionSqlDiscovery::discoverExtensionDdlFiles($root, TierRegistry::names($this->projectRoot))
        );
        $cleanFiles = array_values(array_unique(array_filter(
            $files,
            static fn(string $f): bool => !is_link($f) && is_file($f)
        )));
        if ($cleanFiles === []) {
            return [];
        }

        $parser = new SqlTableDefinitionParser(projectRoot: $engineRoot);
        $expanded = MultiTierSchemaExpansionHelper::expandAndFilter(
            $parser->parseFiles($cleanFiles),
            [$prefix],
            $engineRoot
        );

        $expected = [];
        foreach (array_keys($expanded) as $tableName) {
            $lower = strtolower($tableName);
            if (str_starts_with($lower, $prefix . 'core_')) {
                $expected[$lower] = true;
            }
        }

        return $expected;
    }

    /**
     * @param list<string> $candidates
     * @return array{0: list<string>, 1: list<string>}
     */
    private function partitionEmptyAndPopulatedTables(array $candidates): array
    {
        $empty = [];
        $populated = [];
        foreach ($candidates as $table) {
            if ($this->isTableVerifiedEmpty($table)) {
                $empty[] = $table;
            } else {
                $populated[] = $table;
            }
        }

        return [$empty, $populated];
    }

    private function isTableVerifiedEmpty(string $table): bool
    {
        $qTable = SqlIdentifierValidator::quote($table);
        try {
            $stmt = $this->pdo->query("SELECT 1 FROM {$qTable} LIMIT 1");

            return $stmt !== false && $stmt->fetchColumn() === false;
        } catch (PDOException $e) {
            error_log('[RetiredCoreTableGuard] Preserving uninspectable table ' . $table . ': ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param list<string> $emptyTables
     * @return array{0: int, 1: list<string>}
     */
    private function dropEmptyTablesInPasses(array $emptyTables): array
    {
        $pending = $emptyTables;
        $dropped = 0;
        while ($pending !== []) {
            $nextPending = [];
            $droppedInPass = 0;
            foreach ($pending as $table) {
                $qTable = SqlIdentifierValidator::quote($table);
                try {
                    $this->pdo->exec("DROP TABLE IF EXISTS {$qTable}");
                    $dropped++;
                    $droppedInPass++;
                } catch (PDOException) {
                    $nextPending[] = $table;
                }
            }
            if ($droppedInPass === 0) {
                return [$dropped, $nextPending];
            }
            $pending = $nextPending;
        }

        return [$dropped, []];
    }
}
