<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Updater\Dto\SchemaDriftItemDto;
use Exception;
use PDO;

/**
 * Compares declared same-tier `FOREIGN KEY` and named `CHECK` constraints against live MariaDB/MySQL
 * `SHOW CREATE TABLE` metadata, and performs orphan-row pre-checks before applying missing same-tier foreign keys.
 *
 * @phpstan-import-type ParsedConstraint from SqlConstraintDefinitionExtractor
 */
final readonly class SchemaConstraintDriftComparator
{
    public function __construct(
        private PDO $pdo,
        private SchemaDriverIntrospector $introspector,
    ) {
    }

    /**
     * @param array<string, ParsedConstraint> $expectedConstraints
     * @param array<string, bool>             $liveTables
     * @return list<SchemaDriftItemDto>
     */
    public function compareTableConstraints(
        string $tableName,
        array $expectedConstraints,
        string $driver,
        array $liveTables,
    ): array {
        if ($driver === 'sqlite' || $expectedConstraints === []) {
            return [];
        }
        $liveDdl = $this->introspector->fetchLiveCreateTableDdl($tableName);
        if ($liveDdl === '') {
            return [];
        }

        $drifts = $this->buildRedundantCoOwnerFkDropDrifts($tableName, $expectedConstraints, $liveDdl);
        $strictByName = str_ends_with($tableName, '_co_owners');
        foreach ($expectedConstraints as $constraintName => $def) {
            if ($this->isConstraintPresentInDdl($liveDdl, $constraintName, $def, $strictByName)) {
                continue;
            }
            if ($def['type'] === 'FOREIGN_KEY' && !isset($liveTables[$def['ref_table']])) {
                continue;
            }

            $expectedLabel = $def['type'] === 'FOREIGN_KEY'
                ? sprintf(
                    'FOREIGN KEY (%s) REFERENCES %s(%s)',
                    implode(',', $def['local_columns']),
                    $def['ref_table'],
                    implode(',', $def['ref_columns'])
                )
                : sprintf('CHECK (%s)', $def['expression']);

            $drifts[] = new SchemaDriftItemDto(
                SchemaDriftItemDto::OP_ADD_CONSTRAINT,
                $tableName,
                $constraintName,
                $expectedLabel,
                null,
                $def['add_sql']
            );
        }

        return $drifts;
    }

    /**
     * Verifies whether adding a same-tier foreign key is safe (0 orphan rows in the live database).
     *
     * @param ParsedConstraint|null $def
     */
    public function canSafelyApplyConstraint(string $tableName, ?array $def, string $driver): bool
    {
        if ($driver === 'sqlite' || $def === null) {
            return false;
        }
        if ($def['type'] !== 'FOREIGN_KEY') {
            return true;
        }
        $hasValidColumns = count($def['local_columns']) === count($def['ref_columns']) && $def['local_columns'] !== [];

        return $hasValidColumns && $this->hasZeroOrphanRows($tableName, $def);
    }

    /** @param ParsedConstraint $def */
    private function hasZeroOrphanRows(string $tableName, array $def): bool
    {
        try {
            $safeLocal = SqlIdentifierValidator::quote($tableName);
            $safeRef = SqlIdentifierValidator::quote($def['ref_table']);
            $nonNullChecks = [];
            $joinPairs = [];
            foreach ($def['local_columns'] as $idx => $locCol) {
                $qLoc = SqlIdentifierValidator::quote($locCol);
                $qRef = SqlIdentifierValidator::quote($def['ref_columns'][$idx]);
                $nonNullChecks[] = "c.{$qLoc} IS NOT NULL";
                $joinPairs[] = "p.{$qRef} = c.{$qLoc}";
            }
            $firstRef = SqlIdentifierValidator::quote($def['ref_columns'][0]);
            $sql = sprintf(
                'SELECT 1 FROM %s AS c LEFT JOIN %s AS p ON %s WHERE %s AND p.%s IS NULL LIMIT 1',
                $safeLocal,
                $safeRef,
                implode(' AND ', $joinPairs),
                implode(' AND ', $nonNullChecks),
                $firstRef
            );
            $stmt = $this->pdo->query($sql);
            if ($stmt === false) {
                return false;
            }
            $hasOrphan = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

            return !$hasOrphan;
        } catch (Exception $e) {
            error_log('[SchemaConstraintDriftComparator] Orphan check failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param array<string, ParsedConstraint> $expectedConstraints
     * @return list<SchemaDriftItemDto>
     */
    private function buildRedundantCoOwnerFkDropDrifts(
        string $tableName,
        array $expectedConstraints,
        string $liveDdl,
    ): array {
        if (!str_ends_with($tableName, '_co_owners')) {
            return [];
        }
        preg_match_all('/\bCONSTRAINT\s+`(fk_[a-z0-9_]+_[0-9a-f]{8}_co_rec)`\s+FOREIGN\s+KEY/i', $liveDdl, $m);
        $drops = [];
        foreach ($m[1] as $fkName) {
            if (!isset($expectedConstraints[$fkName])) {
                $drops[] = new SchemaDriftItemDto(
                    SchemaDriftItemDto::OP_DROP_CONSTRAINT,
                    $tableName,
                    $fkName,
                    '(absent)',
                    'FOREIGN KEY ' . $fkName,
                    sprintf('ALTER TABLE `%s` DROP FOREIGN KEY `%s`;', $tableName, $fkName)
                );
            }
        }

        return $drops;
    }

    /**
     * @param ParsedConstraint $def
     */
    private function isConstraintPresentInDdl(
        string $liveDdl,
        string $constraintName,
        array $def,
        bool $strictByName = false,
    ): bool {
        $byName = '/\bCONSTRAINT\s+`?' . preg_quote($constraintName, '/') . '`?\b/i';
        if (preg_match($byName, $liveDdl) === 1) {
            return true;
        }
        if (!$strictByName && $def['type'] === 'FOREIGN_KEY' && $def['local_columns'] !== []) {
            $colsRegex = implode('\s*,\s*', array_map(
                static fn(string $c): string => '`?' . preg_quote($c, '/') . '`?',
                $def['local_columns']
            ));
            $fkSig = '/\bFOREIGN\s+KEY\s*\(\s*' . $colsRegex . '\s*\)\s*REFERENCES\s+`?'
                . preg_quote($def['ref_table'], '/') . '`?\b/i';

            return preg_match($fkSig, $liveDdl) === 1;
        }

        return false;
    }
}
