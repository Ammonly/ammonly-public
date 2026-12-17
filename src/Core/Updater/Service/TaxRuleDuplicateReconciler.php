<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;

/**
 * Deduplicates legacy seeded tax rules and disambiguates operator-customized duplicates
 * in `*_mod_tax_rules_records` before `DeclarativeSchemaSynchronizer` applies `uk_tax_rule_name`.
 */
final readonly class TaxRuleDuplicateReconciler
{
    private const string TABLE_SUFFIX = '_mod_tax_rules_records';
    private const string UNIQUE_INDEX_NAME = 'uk_tax_rule_name';
    private const int MAX_RULE_NAME_LEN = 100;
    private const array SIGNATURE_COLUMNS = [
        'priority',
        'customer_type',
        'geo_zone',
        'item_type',
        'target_tax_rate_id',
        'is_active',
        'special_access',
    ];

    public function __construct(
        private PDO $pdo,
        private SchemaDriverIntrospector $introspector,
    ) {
    }

    /** @param list<string> $candidateTables */
    public function reconcile(array $candidateTables, string $driver): int
    {
        $targets = $this->resolveTargetTables($candidateTables, $driver);
        $totalChanges = 0;
        foreach ($targets as $tableName) {
            $totalChanges += $this->reconcileTable($tableName, $driver);
        }

        return $totalChanges;
    }

    /**
     * @param list<string> $candidateTables
     * @return list<string>
     */
    private function resolveTargetTables(array $candidateTables, string $driver): array
    {
        $liveTables = $this->introspector->fetchLiveTables($driver);
        $liveByLower = [];
        foreach (array_keys($liveTables) as $liveName) {
            $liveByLower[strtolower($liveName)] = $liveName;
        }

        $matched = [];
        foreach ([...$candidateTables, ...array_keys($liveTables)] as $candidate) {
            $lower = strtolower(trim($candidate));
            if (str_ends_with($lower, self::TABLE_SUFFIX) && isset($liveByLower[$lower])) {
                $actual = $liveByLower[$lower];
                $matched[$actual] = $actual;
            }
        }

        return array_values($matched);
    }

    private function reconcileTable(string $tableName, string $driver): int
    {
        $indexes = $this->introspector->fetchLiveIndexes($tableName, $driver);
        $columns = $this->introspector->fetchLiveColumns($tableName, $driver);
        $alreadyUnique = ($indexes[self::UNIQUE_INDEX_NAME]['unique'] ?? false) === true;
        if ($alreadyUnique || !isset($columns['id'], $columns['rule_name'])) {
            return 0;
        }

        $sigCols = array_values(array_intersect(self::SIGNATURE_COLUMNS, array_keys($columns)));
        $rows = $this->fetchOrderedRows($tableName, $sigCols);
        if (count($rows) < 2) {
            return 0;
        }

        return $this->applyTableDeduplication($tableName, $rows, $sigCols);
    }

    /**
     * @param list<string> $sigCols
     * @return list<array<string, mixed>>
     */
    private function fetchOrderedRows(string $tableName, array $sigCols): array
    {
        $selectCols = array_map(
            static fn(string $col): string => SqlIdentifierValidator::quote($col),
            ['id', 'rule_name', ...$sigCols]
        );
        $sql = sprintf(
            'SELECT %s FROM %s ORDER BY %s ASC',
            implode(', ', $selectCols),
            SqlIdentifierValidator::quote($tableName),
            SqlIdentifierValidator::quote('id')
        );
        $stmt = $this->pdo->query($sql);

        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $sigCols
     */
    private function applyTableDeduplication(string $tableName, array $rows, array $sigCols): int
    {
        /** @var array<string, list<array<string, mixed>>> $groups */
        $groups = [];
        /** @var array<string, true> $takenKeys */
        $takenKeys = [];
        foreach ($rows as $row) {
            $key = self::normalizeRuleKey((string) ($row['rule_name'] ?? ''));
            $groups[$key][] = $row;
            $takenKeys[$key] = true;
        }

        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $quotedId = SqlIdentifierValidator::quote('id');
        $quotedRuleName = SqlIdentifierValidator::quote('rule_name');
        $deleteStmt = $this->pdo->prepare(sprintf('DELETE FROM %s WHERE %s = :id', $quotedTable, $quotedId));
        $updateStmt = $this->pdo->prepare(
            sprintf('UPDATE %s SET %s = :rule_name WHERE %s = :id', $quotedTable, $quotedRuleName, $quotedId)
        );

        $changes = 0;
        foreach ($groups as $groupRows) {
            if (count($groupRows) < 2) {
                continue;
            }
            $changes += $this->reconcileDuplicateGroup($groupRows, $sigCols, $takenKeys, $deleteStmt, $updateStmt);
        }

        return $changes;
    }

    /**
     * @param list<array<string, mixed>> $groupRows
     * @param list<string>               $sigCols
     * @param array<string, true>        $takenKeys
     */
    private function reconcileDuplicateGroup(
        array $groupRows,
        array $sigCols,
        array &$takenKeys,
        \PDOStatement $deleteStmt,
        \PDOStatement $updateStmt,
    ): int {
        $seenSignatures = [self::computeSignature($groupRows[0], $sigCols) => true];
        $changes = 0;

        for ($i = 1, $count = count($groupRows); $i < $count; $i++) {
            $row = $groupRows[$i];
            $id = (int) ($row['id'] ?? 0);
            $sig = self::computeSignature($row, $sigCols);
            if (isset($seenSignatures[$sig])) {
                $deleteStmt->execute([':id' => $id]);
            } else {
                $seenSignatures[$sig] = true;
                $newName = self::buildDisambiguatedName((string) ($row['rule_name'] ?? ''), $id, $takenKeys);
                $updateStmt->execute([':rule_name' => $newName, ':id' => $id]);
            }
            $changes++;
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $sigCols
     */
    private static function computeSignature(array $row, array $sigCols): string
    {
        $parts = [];
        foreach ($sigCols as $col) {
            $val = $row[$col] ?? null;
            $parts[$col] = is_scalar($val) ? strtolower(trim((string) $val)) : null;
        }

        return (string) json_encode($parts);
    }

    /** @param array<string, true> $takenKeys */
    private static function buildDisambiguatedName(string $rawName, int $id, array &$takenKeys): string
    {
        $base = trim($rawName);
        $attempt = 1;
        do {
            $suffix = $attempt === 1 ? sprintf(' (#%d)', $id) : sprintf(' (#%d-%d)', $id, $attempt);
            $maxBaseLen = max(1, self::MAX_RULE_NAME_LEN - mb_strlen($suffix, 'UTF-8'));
            $candidate = rtrim(mb_substr($base, 0, $maxBaseLen, 'UTF-8')) . $suffix;
            $candidateKey = self::normalizeRuleKey($candidate);
            $attempt++;
        } while (isset($takenKeys[$candidateKey]));

        $takenKeys[$candidateKey] = true;

        return $candidate;
    }

    private static function normalizeRuleKey(string $ruleName): string
    {
        return mb_strtolower(trim($ruleName), 'UTF-8');
    }
}
