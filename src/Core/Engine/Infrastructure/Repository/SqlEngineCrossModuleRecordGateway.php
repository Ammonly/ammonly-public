<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Domain\Contract\EngineCrossModuleRecordGatewayInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * PDO-backed pack-availability-safe cross-module record gateway.
 *
 * Centralizes schema-checked cross-module record reads, batched lookups, filtered queries, and targeted
 * column updates behind `SqlTableSchemaHelper`, `SqlIdentifierValidator`, and `RecordSecurityRowReader`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineCrossModuleRecordGateway implements EngineCrossModuleRecordGatewayInterface
{
    private RecordSecurityRowReader $securityReader;

    public function __construct(
        private PDO $pdo,
        ?RecordSecurityRowReader $securityReader = null,
    ) {
        $this->securityReader = $securityReader ?? new RecordSecurityRowReader();
    }

    public function hasTable(string $tableName): bool
    {
        return SqlIdentifierValidator::isValid($tableName)
            && SqlTableSchemaHelper::tableExists($this->pdo, $tableName);
    }

    public function hasColumn(string $tableName, string $columnName): bool
    {
        return SqlIdentifierValidator::isValid($tableName)
            && SqlIdentifierValidator::isValid($columnName)
            && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $columnName);
    }

    public function recordExists(
        string $tableName,
        int $recordId,
        bool $requireAvailable = true,
        string $primaryKey = 'id',
    ): bool {
        if ($recordId <= 0 || !$this->hasColumn($tableName, $primaryKey)) {
            return false;
        }
        $row = $this->securityReader->fetch($this->pdo, $tableName, $recordId, [], $primaryKey);
        if ($row === null) {
            return false;
        }

        return !$requireAvailable
            || !array_key_exists('special_access', $row)
            || (int) $row['special_access'] === 1;
    }

    public function findRecordById(
        string $tableName,
        int $recordId,
        array $columns = [],
        string $primaryKey = 'id',
    ): ?array {
        if ($recordId <= 0 || !$this->hasTable($tableName)) {
            return null;
        }

        return $this->securityReader->fetch($this->pdo, $tableName, $recordId, $columns, $primaryKey);
    }

    public function findRecordsByIds(
        string $tableName,
        array $recordIds,
        array $columns = [],
        string $primaryKey = 'id',
    ): array {
        if ($recordIds === [] || !$this->hasTable($tableName)) {
            return [];
        }

        return $this->securityReader->fetchBatch($this->pdo, $tableName, $recordIds, $columns, $primaryKey);
    }

    public function findRecordsWhere(
        string $tableName,
        array $criteria,
        array $columns = [],
        int $limit = 100,
        string $orderByColumn = 'id',
        string $orderDirection = 'ASC',
    ): array {
        if (!$this->hasTable($tableName)) {
            return [];
        }
        $physical = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $selectCols = $this->resolveExistingSelectColumns($physical, $columns);
        [$whereClauses, $params, $valid] = $this->buildCriteriaSql($physical, $criteria);
        if (!$valid || $selectCols === []) {
            return [];
        }

        $safeTable = SqlIdentifierValidator::quote($tableName);
        $whereSql = $whereClauses !== [] ? ' WHERE ' . implode(' AND ', $whereClauses) : '';
        $orderSql = $this->buildOrderByClause($physical, $orderByColumn, $orderDirection);
        $boundedLimit = max(1, min(1000, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $selectCols) . " FROM {$safeTable}{$whereSql}{$orderSql} LIMIT {$boundedLimit}"
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function updateRecordColumns(
        string $tableName,
        int $recordId,
        array $columnValues,
        string $primaryKey = 'id',
    ): bool {
        if ($recordId <= 0 || $columnValues === [] || !$this->hasColumn($tableName, $primaryKey)) {
            return false;
        }
        $physical = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $assignments = [];
        $params = [':_pk_id' => $recordId];
        $idx = 0;
        foreach ($columnValues as $column => $value) {
            if (
                $column === $primaryKey
                || !isset($physical[$column])
                || !SqlIdentifierValidator::isValid($column)
            ) {
                continue;
            }
            $param = ':_upd_' . $idx++;
            $assignments[] = SqlIdentifierValidator::quote($column) . ' = ' . $param;
            $params[$param] = self::normalizeBindScalar($value);
        }
        if ($assignments === []) {
            return false;
        }
        if (isset($physical['updated_at']) && !array_key_exists('updated_at', $columnValues)) {
            $assignments[] = '`updated_at` = CURRENT_TIMESTAMP';
        }

        $sql = 'UPDATE ' . SqlIdentifierValidator::quote($tableName)
            . ' SET ' . implode(', ', $assignments)
            . ' WHERE ' . SqlIdentifierValidator::quote($primaryKey) . ' = :_pk_id';
        $stmt = $this->pdo->prepare($sql);

        return $stmt->execute($params);
    }

    /** @param array<string, mixed> $physical */
    private function buildOrderByClause(array $physical, string $orderByColumn, string $orderDirection): string
    {
        if (!isset($physical[$orderByColumn]) || !SqlIdentifierValidator::isValid($orderByColumn)) {
            return '';
        }
        $dir = strtoupper($orderDirection) === 'DESC' ? 'DESC' : 'ASC';

        return ' ORDER BY ' . SqlIdentifierValidator::quote($orderByColumn) . ' ' . $dir;
    }

    /**
     * @param array<string, mixed> $physical
     * @param list<string>         $requested
     * @return list<string>
     */
    private function resolveExistingSelectColumns(array $physical, array $requested): array
    {
        $candidates = $requested !== []
            ? array_values(array_unique(['id', ...$requested]))
            : array_keys($physical);
        $quoted = [];
        foreach ($candidates as $col) {
            if (isset($physical[$col]) && SqlIdentifierValidator::isValid($col)) {
                $quoted[] = SqlIdentifierValidator::quote($col);
            }
        }

        return $quoted;
    }

    /**
     * @param array<string, mixed>                                       $physical
     * @param array<string, int|float|string|bool|list<int|string>|null> $criteria
     * @return array{0: list<string>, 1: array<string, mixed>, 2: bool}
     */
    private function buildCriteriaSql(array $physical, array $criteria): array
    {
        $clauses = [];
        $params = [];
        $idx = 0;
        foreach ($criteria as $col => $val) {
            if (!isset($physical[$col]) || !SqlIdentifierValidator::isValid($col)) {
                return [[], [], false];
            }
            $clause = $this->buildSingleCriterionClause(SqlIdentifierValidator::quote($col), $val, $params, $idx);
            if ($clause === null) {
                return [[], [], false];
            }
            $clauses[] = $clause;
        }

        return [$clauses, $params, true];
    }

    /**
     * @param int|float|string|bool|list<int|string>|null $val
     * @param array<string, mixed>                        $params
     */
    private function buildSingleCriterionClause(string $quotedCol, mixed $val, array &$params, int &$idx): ?string
    {
        if ($val === null) {
            return "{$quotedCol} IS NULL";
        }
        if (!is_array($val)) {
            $p = ':_crit_' . $idx++;
            $params[$p] = self::normalizeBindScalar($val);

            return "{$quotedCol} = {$p}";
        }
        $placeholders = [];
        foreach ($val as $item) {
            $p = ':_crit_' . $idx++;
            $placeholders[] = $p;
            $params[$p] = $item;
        }

        return $placeholders !== []
            ? "{$quotedCol} IN (" . implode(', ', $placeholders) . ')'
            : null;
    }

    private static function normalizeBindScalar(int|float|string|bool|null $value): int|float|string|null
    {
        if (!is_bool($value)) {
            return $value;
        }

        return $value ? 1 : 0;
    }
}
