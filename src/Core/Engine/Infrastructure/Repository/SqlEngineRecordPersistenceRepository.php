<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineRecordPersistenceRepositoryInterface;
use App\Shared\Utils\JsonArrayHelper;
use Exception;
use PDO;
use PDOStatement;
use UnexpectedValueException;

/**
 * SQL implementation of `EngineRecordPersistenceRepositoryInterface`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineRecordPersistenceRepository implements EngineRecordPersistenceRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
        private ?PDO $userPdo = null,
    ) {
    }

    /** {@inheritdoc} */
    public function insertRow(string $tableName, array $rowData): int
    {
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $columns = array_keys($rowData);
        $quotedCols = array_map(static fn(string $col): string => SqlIdentifierValidator::quote($col), $columns);
        $placeholders = array_map(static fn(string $col): string => ':' . $col, $columns);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $safeTable,
            implode(', ', $quotedCols),
            implode(', ', $placeholders)
        );
        $stmt = $this->pdo->prepare($sql);
        foreach ($rowData as $key => $value) {
            $boundVal = is_array($value) ? JsonArrayHelper::encode($value, '[]') : $value;
            $stmt->bindValue(':' . $key, $boundVal);
        }
        $stmt->execute();

        return (int) $this->pdo->lastInsertId();
    }

    /** {@inheritdoc} */
    public function updateColumns(
        string $tableName,
        string $primaryKey,
        int $id,
        array $physicalDiff,
        ?string $replicateTable = null,
    ): void {
        $setClauses = [];
        $params = [':id' => $id];
        foreach ($physicalDiff as $column => $change) {
            $safeCol = SqlIdentifierValidator::quote($column);
            $paramName = ':set_' . str_replace('-', '_', $column);
            $setClauses[] = sprintf('%s = %s', $safeCol, $paramName);
            $newVal = $change['new'];
            $params[$paramName] = is_array($newVal) ? JsonArrayHelper::encode($newVal, '[]') : $newVal;
        }
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safePk = SqlIdentifierValidator::quote($primaryKey);
        $sql = sprintf('UPDATE %s SET %s WHERE %s = :id', $safeTable, implode(', ', $setClauses), $safePk);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $this->replicateToUserPdo($safeTable, $replicateTable, $sql, $params);
    }

    /** {@inheritdoc} */
    public function touchUpdatedAt(string $tableName, string $primaryKey, int $id): void
    {
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safePk = SqlIdentifierValidator::quote($primaryKey);
        $stmt = $this->pdo->prepare("UPDATE {$safeTable} SET `updated_at` = CURRENT_TIMESTAMP WHERE {$safePk} = :id");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** {@inheritdoc} */
    public function deleteById(string $tableName, string $primaryKey, int $id): void
    {
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safePk = SqlIdentifierValidator::quote($primaryKey);
        $stmt = $this->pdo->prepare(sprintf('DELETE FROM %s WHERE %s = :id', $safeTable, $safePk));
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** {@inheritdoc} */
    public function updateStatus(
        string $tableName,
        string $primaryKey,
        string $statusColumn,
        int $id,
        int $newStatus,
        ?string $replicateTable = null,
    ): void {
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safeCol = SqlIdentifierValidator::quote($statusColumn);
        $safePk = SqlIdentifierValidator::quote($primaryKey);
        $sql = sprintf('UPDATE %s SET %s = :status WHERE %s = :id', $safeTable, $safeCol, $safePk);
        $params = [':status' => $newStatus, ':id' => $id];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $this->replicateToUserPdo($safeTable, $replicateTable, $sql, $params);
    }

    /** {@inheritdoc} */
    public function fetchSnapshotRow(
        string $sql,
        int $id,
        array $extraParams,
        string $moduleName,
    ): array|false {
        $stmt = $this->pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement) {
            throw new UnexpectedValueException(sprintf(
                'Failed to prepare snapshot query for module "%s" record #%d.',
                $moduleName,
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

        return is_array($row) ? $row : false;
    }

    /** {@inheritdoc} */
    public function introspectColumnNames(string $tableName): array
    {
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $quoted = SqlIdentifierValidator::quote($tableName);
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->query(sprintf('PRAGMA table_info(%s)', $quoted));
                $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                $names = array_map(static fn(array $r): string => (string) ($r['name'] ?? ''), $rows);

                return array_values(array_filter($names, static fn(string $c): bool => $c !== ''));
            }

            $stmt = $this->pdo->query(sprintf('DESCRIBE %s', $quoted));

            /** @var list<string> */
            return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
        } catch (Exception $e) {
            error_log('Describe table failed for snapshot: ' . $e->getMessage());

            return [];
        }
    }

    /** @param array<string, mixed> $params */
    private function replicateToUserPdo(
        string $quotedSourceTable,
        ?string $replicateTable,
        string $sql,
        array $params,
    ): void {
        if ($replicateTable === null || $this->userPdo === null || $this->userPdo === $this->pdo) {
            return;
        }
        $quotedUserTable = SqlIdentifierValidator::quote($replicateTable);
        $userSql = str_replace($quotedSourceTable, $quotedUserTable, $sql);
        try {
            $stmt = $this->userPdo->prepare($userSql);
            $stmt->execute($params);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }
}
