<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineGridQueryExecutionRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of `EngineGridQueryExecutionRepositoryInterface`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineGridQueryExecutionRepository implements EngineGridQueryExecutionRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function fetchAssocRows(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    /** {@inheritdoc} */
    public function fetchIntColumnList(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var array<int, int|string> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();

        return array_values(array_map('intval', $rows));
    }

    /** {@inheritdoc} */
    public function fetchIntScalar(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $val = $stmt->fetchColumn();
        $stmt->closeCursor();

        return ($val !== false && $val !== null) ? (int) $val : 0;
    }

    /** {@inheritdoc} */
    public function probeMatchingRowExists(string $table, string $whereSql, array $bindings = []): ?bool
    {
        try {
            $quotedTable = SqlIdentifierValidator::quote($table);
            $stmt = $this->pdo->prepare("SELECT 1 FROM {$quotedTable} WHERE {$whereSql} LIMIT 1");
            if ($stmt === false || !$stmt->execute($bindings)) {
                return false;
            }
            $exists = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

            return $exists;
        } catch (PDOException $e) {
            error_log('[CoOwnerClauseBuilder::runExistsProbe] ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function probeColumnSelectability(string $tableName, string $columnName): bool
    {
        $hasColumn = false;
        try {
            $quotedTable = SqlIdentifierValidator::quote($tableName);
            $quotedCol = SqlIdentifierValidator::quote($columnName);
            $stmt = $this->pdo->query(sprintf('SELECT %s FROM %s LIMIT 0', $quotedCol, $quotedTable));
            if ($stmt !== false) {
                $stmt->closeCursor();
                $hasColumn = true;
            }
        } catch (PDOException) {
            $hasColumn = false;
        }

        return $hasColumn;
    }
}
