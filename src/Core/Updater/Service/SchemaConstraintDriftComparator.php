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
        $liveFks = $this->parseLiveForeignKeys($liveDdl);
        $strictByName = str_ends_with($tableName, '_co_owners');
        foreach ($expectedConstraints as $constraintName => $def) {
            $staleFkName = $this->resolveStaleForeignKeyToDrop($constraintName, $def, $liveFks, $strictByName);
            $isPresent = $staleFkName === null
                && $this->isConstraintPresent($liveDdl, $constraintName, $def, $liveFks, $strictByName);
            if ($isPresent) {
                continue;
            }
            if ($def['type'] === 'FOREIGN_KEY' && !isset($liveTables[$def['ref_table']])) {
                continue;
            }
            if ($staleFkName !== null) {
                $drifts[] = new SchemaDriftItemDto(
                    SchemaDriftItemDto::OP_DROP_CONSTRAINT,
                    $tableName,
                    $staleFkName,
                    '(updated definition)',
                    'FOREIGN KEY ' . $staleFkName,
                    sprintf('ALTER TABLE `%s` DROP FOREIGN KEY `%s`;', $tableName, $staleFkName)
                );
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
     * @param ParsedConstraint                                                                                      $def
     * @param list<array{name: string, local_columns: list<string>, ref_table: string, ref_columns: list<string>,
     *     on_delete: string, on_update: string}> $liveFks
     */
    private function isConstraintPresent(
        string $liveDdl,
        string $constraintName,
        array $def,
        array $liveFks,
        bool $strictByName = false,
    ): bool {
        if ($def['type'] !== 'FOREIGN_KEY') {
            return preg_match('/\bCONSTRAINT\s+`?' . preg_quote($constraintName, '/') . '`?\b/i', $liveDdl) === 1;
        }
        foreach ($liveFks as $fk) {
            $nameMatches = strcasecmp($fk['name'], $constraintName) === 0;
            if (($nameMatches || !$strictByName) && $this->foreignKeyMatchesExpected($fk, $def)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param ParsedConstraint                                                                                      $def
     * @param list<array{name: string, local_columns: list<string>, ref_table: string, ref_columns: list<string>,
     *     on_delete: string, on_update: string}> $liveFks
     */
    private function resolveStaleForeignKeyToDrop(
        string $constraintName,
        array $def,
        array $liveFks,
        bool $strictByName,
    ): ?string {
        if ($def['type'] !== 'FOREIGN_KEY') {
            return null;
        }
        $staleName = null;
        $foundExactName = false;
        foreach ($liveFks as $fk) {
            if ($fk['name'] !== '' && strcasecmp($fk['name'], $constraintName) === 0) {
                $foundExactName = true;
                $staleName = $this->foreignKeyMatchesExpected($fk, $def) ? null : $fk['name'];
                break;
            }
        }
        if (!$foundExactName && !$strictByName) {
            $staleName = $this->findStaleForeignKeyByColumns($def, $liveFks);
        }

        return $staleName;
    }

    /**
     * @param ParsedConstraint                                                                                      $def
     * @param list<array{name: string, local_columns: list<string>, ref_table: string, ref_columns: list<string>,
     *     on_delete: string, on_update: string}> $liveFks
     */
    private function findStaleForeignKeyByColumns(array $def, array $liveFks): ?string
    {
        foreach ($liveFks as $fk) {
            if ($fk['name'] !== ''
                && $fk['local_columns'] === $def['local_columns']
                && strcasecmp($fk['ref_table'], $def['ref_table']) === 0
                && !$this->foreignKeyMatchesExpected($fk, $def)
            ) {
                return $fk['name'];
            }
        }

        return null;
    }

    /**
     * @param array{name: string, local_columns: list<string>, ref_table: string, ref_columns: list<string>,
     *     on_delete: string, on_update: string} $liveFk
     * @param ParsedConstraint $def
     */
    private function foreignKeyMatchesExpected(array $liveFk, array $def): bool
    {
        $expDel = SqlConstraintDefinitionExtractor::normalizeReferentialAction($def['on_delete'] ?? null);
        $expUpd = SqlConstraintDefinitionExtractor::normalizeReferentialAction($def['on_update'] ?? null);

        return $liveFk['local_columns'] === $def['local_columns']
            && strcasecmp($liveFk['ref_table'], $def['ref_table']) === 0
            && $liveFk['ref_columns'] === $def['ref_columns']
            && $liveFk['on_delete'] === $expDel
            && $liveFk['on_update'] === $expUpd;
    }

    /**
     * @return list<array{name: string, local_columns: list<string>, ref_table: string, ref_columns: list<string>,
     *     on_delete: string, on_update: string}>
     */
    private function parseLiveForeignKeys(string $liveDdl): array
    {
        $re = '/(?:CONSTRAINT\s+`?(\w+)`?\s+)?FOREIGN\s+KEY\s*\(([^)]+)\)\s*REFERENCES\s+`?(\w+)`?\s*\(([^)]+)\)'
            . '((?:\s+ON\s+(?:DELETE|UPDATE)\s+(?:SET\s+NULL|SET\s+DEFAULT|NO\s+ACTION|CASCADE|RESTRICT))*)/i';
        if (preg_match_all($re, $liveDdl, $matches, PREG_SET_ORDER) < 1) {
            return [];
        }
        $parsed = [];
        foreach ($matches as $m) {
            [$onDel, $onUpd] = SqlConstraintDefinitionExtractor::extractReferentialActions($m[5]);
            $parsed[] = [
                'name'          => $m[1],
                'local_columns' => $this->splitIdentifierList($m[2]),
                'ref_table'     => $m[3],
                'ref_columns'   => $this->splitIdentifierList($m[4]),
                'on_delete'     => $onDel,
                'on_update'     => $onUpd,
            ];
        }

        return $parsed;
    }

    /** @return list<string> */
    private function splitIdentifierList(string $raw): array
    {
        $cols = [];
        foreach (explode(',', $raw) as $token) {
            $clean = trim($token, " \t\n\r\0\x0B`");
            if ($clean !== '') {
                $cols[] = $clean;
            }
        }

        return $cols;
    }
}
