<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\RecordScopeIndex;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * Enforces canonical record-access scope indexing (`idx_scope_<hash>`) and prunes redundant legacy indexes
 * (`special_access` single-column prefix, duplicate `(special_access, owner, id)`, legacy per-column `idx_ft_*`,
 * and `idx_srch_*` on `*text` columns) in at most one batched `ALTER TABLE` per table.
 *
 * @phpstan-type IndexMeta array{unique: bool, type: string, columns: list<string>, sub_part?: bool}
 */
final readonly class RecordScopeIndexProvisioner
{
    private const string TEXT_COLUMN_PATTERN = '/^(?:tiny|medium|long)?text\b/i';
    private const string FULL_VARCHAR_PATTERN = '/^(?:var)?char\((\d+)\)/i';

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array<string, array<string, bool>> $schemaMap Lower-cased column names by table.
     * @return int Number of tables altered.
     */
    public function synchronize(array $schemaMap): int
    {
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return 0;
        }
        $indexDefs = SqlTableSchemaHelper::getSchemaIndexDefinitions($this->pdo);
        $alteredTables = 0;
        foreach ($schemaMap as $tableName => $columns) {
            $table = (string) $tableName;
            if (!SqlIdentifierValidator::isValid($table)) {
                continue;
            }
            $clauses = $this->buildTableAlterClauses($table, $columns, $indexDefs[$table] ?? []);
            if ($clauses !== [] && $this->executeBatchedAlter($table, $clauses)) {
                $alteredTables++;
            }
        }
        if ($alteredTables > 0) {
            SqlTableSchemaHelper::resetCache();
        }

        return $alteredTables;
    }

    /**
     * @param array<string, bool>      $columns
     * @param array<string, IndexMeta> $tableIndexes
     * @return list<string>
     */
    private function buildTableAlterClauses(string $tableName, array $columns, array $tableIndexes): array
    {
        [$drops, $adds] = RecordScopeIndex::appliesTo($columns)
            ? $this->collectScopeIndexAlterations($tableName, $tableIndexes)
            : [[], []];
        $this->appendLegacySearchIndexDrops($tableName, $tableIndexes, $drops);

        return [...array_values($drops), ...$adds];
    }

    /**
     * @param array<string, IndexMeta> $tableIndexes
     * @return array{0: array<string, string>, 1: list<string>}
     */
    private function collectScopeIndexAlterations(string $tableName, array $tableIndexes): array
    {
        $canonicalName = RecordScopeIndex::name($tableName);
        $canonicalMeta = $tableIndexes[$canonicalName] ?? null;
        $hasCanonical = $canonicalMeta !== null
            && !$canonicalMeta['unique']
            && $canonicalMeta['type'] === 'BTREE'
            && $canonicalMeta['columns'] === RecordScopeIndex::COLUMNS;

        $drops = [];
        $adds = [];
        if ($canonicalMeta !== null && !$hasCanonical) {
            $drops[$canonicalName] = 'DROP INDEX ' . SqlIdentifierValidator::quote($canonicalName);
        }
        if (!$hasCanonical) {
            $adds[] = 'ADD ' . RecordScopeIndex::keyDefinition($tableName);
        }

        foreach ($tableIndexes as $idxName => $meta) {
            if ($this->isRedundantScopeBtreeIndex($idxName, $canonicalName, $meta)) {
                $drops[$idxName] = 'DROP INDEX ' . SqlIdentifierValidator::quote($idxName);
            }
        }

        return [$drops, $adds];
    }

    /** @param IndexMeta $meta */
    private function isRedundantScopeBtreeIndex(string $idxName, string $canonicalName, array $meta): bool
    {
        if (
            $idxName === 'PRIMARY'
            || $idxName === $canonicalName
            || $meta['unique']
            || $meta['type'] !== 'BTREE'
            || !SqlIdentifierValidator::isValid($idxName)
        ) {
            return false;
        }
        $cols = $meta['columns'];

        return (count($cols) === 1 && $cols[0] === 'special_access') || $cols === RecordScopeIndex::COLUMNS;
    }

    /**
     * @param array<string, IndexMeta> $tableIndexes
     * @param array<string, string>    $drops
     * @param-out array<string, string> $drops
     */
    private function appendLegacySearchIndexDrops(string $tableName, array $tableIndexes, array &$drops): void
    {
        $colTypes = null;
        foreach ($tableIndexes as $idxName => $meta) {
            if (!SqlIdentifierValidator::isValid($idxName) || isset($drops[$idxName])) {
                continue;
            }
            if (str_starts_with($idxName, 'idx_ft_')) {
                $drops[$idxName] = 'DROP INDEX ' . SqlIdentifierValidator::quote($idxName);
                continue;
            }
            if (str_starts_with($idxName, 'idx_srch_')) {
                $colTypes ??= $this->resolveColumnTypes($tableName);
                if ($this->shouldDropSearchBtreeIndex($meta, $colTypes)) {
                    $drops[$idxName] = 'DROP INDEX ' . SqlIdentifierValidator::quote($idxName);
                }
            }
        }
    }

    /**
     * @param IndexMeta             $meta
     * @param array<string, string> $colTypes
     */
    private function shouldDropSearchBtreeIndex(array $meta, array $colTypes): bool
    {
        foreach ($meta['columns'] as $col) {
            $type = $colTypes[$col] ?? '';
            if (preg_match(self::TEXT_COLUMN_PATTERN, $type) === 1) {
                return true;
            }
            if (
                !empty($meta['sub_part'])
                && preg_match(self::FULL_VARCHAR_PATTERN, $type, $m) === 1
                && (int) $m[1] <= 255
            ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private function resolveColumnTypes(string $tableName): array
    {
        $types = [];
        foreach (SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName) as $colName => $meta) {
            $types[(string) $colName] = (string) ($meta['type'] ?? '');
        }

        return $types;
    }

    /** @param list<string> $clauses */
    private function executeBatchedAlter(string $tableName, array $clauses): bool
    {
        try {
            $this->pdo->exec(
                'ALTER TABLE ' . SqlIdentifierValidator::quote($tableName) . ' ' . implode(', ', $clauses)
            );

            return true;
        } catch (PDOException $e) {
            error_log('[RecordScopeIndexProvisioner] Batched ALTER failed on ' . $tableName . ': ' . $e->getMessage());

            return false;
        }
    }
}
