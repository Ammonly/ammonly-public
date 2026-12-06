<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * The one reader of the "security row" of a record: the ownership and lifecycle columns an access decision needs.
 *
 * Services that authorize an operation on a single record or a batch of records call this reader so the column
 * allowlist is defined once and the co-owner list always comes from the co-owner table in the same statement.
 *
 * @package App\Core\Engine\Application\Persistence
 */
final class RecordSecurityRowReader
{
    /** @var list<string> Columns an access decision may read; never credentials or business data. */
    public const array SECURITY_COLUMNS = [
        'id',
        'owner',
        'owner_type',
        'created_by',
        'user_id',
        'co_owners',
        'shared_with',
        'company_id',
        'special_access',
        'record_status',
        'is_superuser',
        'is_system',
    ];
    private const string ROW_ALIAS = '`_sec`';
    private const int BATCH_CHUNK_SIZE = 200;

    /**
     * @param list<string> $extraColumns Operation state columns of the caller (for example `is_locked`).
     * @return array<string, mixed>|null Null when the record does not exist or the table name is not valid.
     */
    public function fetch(
        PDO $pdo,
        string $tableName,
        int $recordId,
        array $extraColumns = [],
        string $primaryKey = 'id',
    ): ?array {
        if (
            $recordId <= 0
            || !SqlIdentifierValidator::isValid($tableName)
            || !SqlIdentifierValidator::isValid($primaryKey)
        ) {
            return null;
        }
        $select = $this->buildSelectList($pdo, $tableName, $extraColumns, $primaryKey);
        if ($select === []) {
            return null;
        }
        $stmt = $pdo->prepare(
            'SELECT ' . implode(', ', $select) . ' FROM ' . SqlIdentifierValidator::quote($tableName) . ' AS '
            . self::ROW_ALIAS . ' WHERE ' . self::ROW_ALIAS . '.' . SqlIdentifierValidator::quote($primaryKey)
            . ' = :security_row_id LIMIT 1'
        );
        $stmt->bindValue(':security_row_id', $recordId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Fetches security rows for multiple record IDs in chunked `IN (...)` statements, keyed by `$primaryKey`.
     *
     * @param array<int|string, int|string> $recordIds
     * @param list<string>                  $extraColumns
     * @return array<int, array<string, mixed>>
     */
    public function fetchBatch(
        PDO $pdo,
        string $tableName,
        array $recordIds,
        array $extraColumns = [],
        string $primaryKey = 'id',
    ): array {
        $cleanIds = array_values(array_unique(array_filter(
            array_map(static fn(mixed $id): int => (int) $id, $recordIds),
            static fn(int $id): bool => $id > 0
        )));
        if (
            $cleanIds === []
            || !SqlIdentifierValidator::isValid($tableName)
            || !SqlIdentifierValidator::isValid($primaryKey)
        ) {
            return [];
        }
        $select = $this->buildSelectList($pdo, $tableName, $extraColumns, $primaryKey);
        if ($select === []) {
            return [];
        }

        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safePk = SqlIdentifierValidator::quote($primaryKey);
        $selectSql = implode(', ', $select);
        $rowsById = [];
        foreach (array_chunk($cleanIds, self::BATCH_CHUNK_SIZE) as $chunk) {
            $placeholders = [];
            foreach ($chunk as $idx => $id) {
                $placeholders[':sec_id_' . $idx] = $id;
            }
            $inSql = implode(', ', array_keys($placeholders));
            $stmt = $pdo->prepare(
                'SELECT ' . $selectSql . ' FROM ' . $safeTable . ' AS ' . self::ROW_ALIAS
                . ' WHERE ' . self::ROW_ALIAS . '.' . $safePk . ' IN (' . $inSql . ')'
            );
            foreach ($placeholders as $ph => $val) {
                $stmt->bindValue($ph, $val, PDO::PARAM_INT);
            }
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row) && isset($row[$primaryKey])) {
                    $rowsById[(int) $row[$primaryKey]] = $row;
                }
            }
        }

        return $rowsById;
    }

    /**
     * @param list<string> $extraColumns
     * @return list<string>
     */
    private function buildSelectList(PDO $pdo, string $tableName, array $extraColumns, string $primaryKey): array
    {
        $physical = SqlTableSchemaHelper::getTableColumns($pdo, $tableName) ?: [$primaryKey => true];
        $wanted = array_values(array_unique([$primaryKey, ...self::SECURITY_COLUMNS, ...$extraColumns]));
        $coOwners = (new CoOwnerSnapshotColumn())->expressionForTable($pdo, $tableName, self::ROW_ALIAS, $primaryKey);
        $select = [];
        foreach ($wanted as $column) {
            if (!SqlIdentifierValidator::isValid($column)) {
                continue;
            }
            if ($column === CoOwnerSnapshotColumn::COLUMN && $coOwners !== null) {
                $select[] = $coOwners;
            } elseif (isset($physical[$column])) {
                $select[] = self::ROW_ALIAS . '.' . SqlIdentifierValidator::quote($column);
            }
        }

        return $select;
    }
}
