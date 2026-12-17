<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use PDO;
use Exception;
use UnexpectedValueException;

/**
 * Resolves database record snapshots and dynamic table column projections.
 */
final class RecordSnapshotResolver implements ResettableCacheInterface
{
    private const int MAX_COLUMN_CACHE = 256;
    private const string ROW_REFERENCE = '{{record_row}}';

    /** @var list<string> Sensitive credential columns excluded from snapshots unless declared in metadata. */
    private const array SENSITIVE_CREDENTIAL_COLUMNS = [
        'password_hash', 'password', 'mfa_secret', 'mfa_backup_codes', 'recovery_codes',
        'remember_token', 'reset_token', 'password_reset_token', 'session_token',
        'totp_secret', 'secret_key', 'key_hash',
    ];

    /** @var array<string, string> Bounded PDO-scoped cache of column projection expressions. */
    private static array $tableColumnsCache = [];

    public static function clearColumnCache(): void
    {
        self::$tableColumnsCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearColumnCache();
    }

    /**
     * Fetches a full record snapshot by primary key, optionally constrained by SQL security clauses.
     *
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $extraParams
     * @return array<string, mixed>
     */
    public function fetchSnapshot(
        PDO $pdo,
        ModuleMetadata $module,
        int $id,
        array $fields = [],
        ?string $whereExtra = null,
        array $extraParams = [],
        bool $forUpdate = false,
    ): array {
        $tableName = $module->tableName;
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safePk = SqlIdentifierValidator::quote($module->primaryKey);
        $declaredKeys = array_map(static fn(FieldMetadata $f): string => $f->fieldKey, $fields);
        $cacheKey = spl_object_id($pdo) . ':' . $tableName . ':' . $module->name . ':'
            . hash('sha256', implode(',', $declaredKeys));
        $colList = BoundedLruMap::get(self::$tableColumnsCache, $cacheKey);
        if (!is_string($colList)) {
            $colList = $this->resolveSnapshotColumns($pdo, $module, $fields);
            BoundedLruMap::put(self::$tableColumnsCache, $cacheKey, $colList, self::MAX_COLUMN_CACHE, self::class);
        }
        $hasExtra = $whereExtra !== null && trim($whereExtra) !== '';
        $colList = $this->bindRowReference($colList, $hasExtra, $safeTable);
        $lockClause = ($forUpdate && $this->isMysqlDriver($pdo) && $pdo->inTransaction()) ? ' FOR UPDATE' : '';
        $sql = $hasExtra
            ? sprintf(
                'SELECT %s FROM %s AS t WHERE t.%s = :id AND (%s) LIMIT 1%s',
                $colList,
                $safeTable,
                $safePk,
                trim($whereExtra),
                $lockClause
            )
            : sprintf('SELECT %s FROM %s WHERE %s = :id LIMIT 1%s', $colList, $safeTable, $safePk, $lockClause);
        $stmt = $pdo->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            throw new UnexpectedValueException(sprintf(
                'Failed to prepare snapshot query for module "%s" record #%d.',
                $module->name,
                $id
            ));
        }
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        foreach ($extraParams as $pName => $pVal) {
            $stmt->bindValue($pName, $pVal);
        }
        $stmt->execute();

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            if ($hasExtra) {
                $this->assertRecordNotHiddenBySecurityFilter($pdo, $module, $safeTable, $safePk, $id);
            }
            throw RecordNotFoundException::forId($module->name, $id);
        }

        return is_array($row) ? $this->stripUndeclaredSensitiveColumns($row, $declaredKeys) : [];
    }

    private function assertRecordNotHiddenBySecurityFilter(
        PDO $pdo,
        ModuleMetadata $module,
        string $safeTable,
        string $safePk,
        int $id,
    ): void {
        $checkStmt = $pdo->prepare(sprintf('SELECT 1 FROM %s WHERE %s = :id LIMIT 1', $safeTable, $safePk));
        if (!$checkStmt instanceof \PDOStatement) {
            throw new UnexpectedValueException(sprintf(
                'Failed to verify snapshot visibility for module "%s" record #%d.',
                $module->name,
                $id
            ));
        }
        $checkStmt->bindValue(':id', $id, PDO::PARAM_INT);
        $checkStmt->execute();
        if ($checkStmt->fetchColumn() !== false) {
            throw new PermissionDeniedException(sprintf(
                'Record #%d in module "%s" is not visible to the current actor.',
                $id,
                $module->name
            ));
        }
    }

    /** Points the correlated co-owner projection at the record row: the `t` alias or the bare table. */
    private function bindRowReference(string $colList, bool $aliased, string $safeTable): string
    {
        return str_replace(self::ROW_REFERENCE, $aliased ? '`t`' : $safeTable, $colList);
    }

    private function isMysqlDriver(PDO $pdo): bool
    {
        try {
            return strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql';
        } catch (Exception $e) {
            error_log('[RecordSnapshotResolver] Driver detection failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $declaredKeys
     * @return array<string, mixed>
     */
    private function stripUndeclaredSensitiveColumns(array $row, array $declaredKeys): array
    {
        $declaredMap = array_fill_keys($declaredKeys, true);
        foreach (self::SENSITIVE_CREDENTIAL_COLUMNS as $col) {
            if (!isset($declaredMap[$col])) {
                unset($row[$col]);
            }
        }

        return $row;
    }

    /**
     * Resolves and formats comma-separated column list for snapshot query.
     *
     * @param PDO $pdo Active PDO connection.
     * @param ModuleMetadata $module Module metadata.
     * @param array<int, FieldMetadata> $fields Field definitions.
     * @return string Quoted SQL column list.
     */
    private function resolveSnapshotColumns(PDO $pdo, ModuleMetadata $module, array $fields): string
    {
        $columns = $this->introspectTableColumns($pdo, $module->tableName);
        if ($columns !== []) {
            $declaredMap = [];
            foreach ($fields as $field) {
                $declaredMap[$field->fieldKey] = true;
            }
            $safeColumns = array_values(array_filter(
                $columns,
                static fn(string $col): bool => $col !== CoOwnerSnapshotColumn::COLUMN
                    && (isset($declaredMap[$col])
                        || !in_array(strtolower($col), self::SENSITIVE_CREDENTIAL_COLUMNS, true))
            ));
            if ($safeColumns !== []) {
                $projections = array_map(
                    static fn(string $c): string => SqlIdentifierValidator::quote($c),
                    $safeColumns
                );
                $coOwners = (new CoOwnerSnapshotColumn())->expression($pdo, $module, self::ROW_REFERENCE);
                if ($coOwners !== null) {
                    $projections[] = $coOwners;
                } elseif (isset($declaredMap[CoOwnerSnapshotColumn::COLUMN])
                    || in_array(CoOwnerSnapshotColumn::COLUMN, $columns, true)
                ) {
                    $projections[] = 'NULL AS ' . SqlIdentifierValidator::quote(CoOwnerSnapshotColumn::COLUMN);
                }

                return implode(', ', $projections);
            }
        }

        if ($fields !== []) {
            return $this->buildColumnsFromFields($module, $fields);
        }

        return SqlIdentifierValidator::quote($module->primaryKey);
    }

    /**
     * Introspects physical table columns from database schema.
     *
     * @param PDO $pdo Active PDO connection.
     * @param string $tableName Physical table name.
     * @return list<string> List of column names.
     */
    private function introspectTableColumns(PDO $pdo, string $tableName): array
    {
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            return $driver === 'sqlite'
                ? $this->fetchSqliteColumns($pdo, $tableName)
                : $this->fetchMysqlColumns($pdo, $tableName);
        } catch (Exception $e) {
            error_log('Describe table failed for snapshot: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetches column list from SQLite schema.
     *
     * @param PDO $pdo Active PDO connection.
     * @param string $tableName Physical table name.
     * @return list<string>
     */
    private function fetchSqliteColumns(PDO $pdo, string $tableName): array
    {
        $colsStmt = $pdo->query(sprintf('PRAGMA table_info(%s)', SqlIdentifierValidator::quote($tableName)));
        if ($colsStmt === false) {
            return [];
        }

        $rows = $colsStmt->fetchAll(PDO::FETCH_ASSOC);
        $names = array_map(static fn(array $r): string => (string)($r['name'] ?? ''), $rows);

        return array_values(array_filter($names, static fn(string $c): bool => $c !== ''));
    }

    /**
     * Fetches column list from MySQL schema.
     *
     * @param PDO $pdo Active PDO connection.
     * @param string $tableName Physical table name.
     * @return list<string>
     */
    private function fetchMysqlColumns(PDO $pdo, string $tableName): array
    {
        $colsStmt = $pdo->query(sprintf('DESCRIBE %s', SqlIdentifierValidator::quote($tableName)));
        if ($colsStmt === false) {
            return [];
        }

        /** @var list<string> */
        return $colsStmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Builds quoted column list from field metadata definitions.
     *
     * @param ModuleMetadata $module Module metadata.
     * @param array<int, FieldMetadata> $fields Field definitions.
     * @return string Quoted comma-separated column list.
     */
    private function buildColumnsFromFields(ModuleMetadata $module, array $fields): string
    {
        $cols = [];
        foreach ($fields as $field) {
            if (!$this->isNonPhysicalField($field)) {
                $cols[] = SqlIdentifierValidator::quote($field->fieldKey);
            }
        }

        $pkCol = SqlIdentifierValidator::quote($module->primaryKey);
        if (!in_array($pkCol, $cols, true)) {
            $cols[] = $pkCol;
        }

        return implode(', ', $cols);
    }

    /**
     * Determines whether a field is virtual, relational, or non-persisted in the main table.
     */
    private function isNonPhysicalField(FieldMetadata $field): bool
    {
        return in_array(
            $field->fieldKey,
            ['is_favorite', 'structures', 'is_pinned', 'default_sort', 'default_order', CoOwnerSnapshotColumn::COLUMN],
            true
        )
            || in_array($field->uitypeName, ['favorite', 'relation_1m_picklist', 'virtual_composite'], true)
            || $field->isVirtual();
    }
}
