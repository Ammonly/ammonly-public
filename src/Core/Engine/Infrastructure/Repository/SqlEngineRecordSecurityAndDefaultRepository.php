<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineRecordSecurityAndDefaultRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of `EngineRecordSecurityAndDefaultRepositoryInterface`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineRecordSecurityAndDefaultRepository implements
    EngineRecordSecurityAndDefaultRepositoryInterface
{
    private const string ROW_ALIAS = '`_sec`';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function ensureGroupConcatMaxBytes(int $maxBytes): void
    {
        try {
            $this->pdo->exec('SET SESSION group_concat_max_len = ' . max(1024, $maxBytes));
        } catch (PDOException $e) {
            error_log('[CoOwnerSnapshotColumn] ' . $e->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function fetchSecurityRow(
        string $tableName,
        string $primaryKey,
        array $selectExpressions,
        int $recordId,
    ): ?array {
        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $selectExpressions)
            . ' FROM ' . SqlIdentifierValidator::quote($tableName) . ' AS ' . self::ROW_ALIAS
            . ' WHERE ' . self::ROW_ALIAS . '.' . SqlIdentifierValidator::quote($primaryKey)
            . ' = :security_row_id LIMIT 1'
        );
        $stmt->bindValue(':security_row_id', $recordId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function fetchSecurityRowBatch(
        string $tableName,
        string $primaryKey,
        array $selectExpressions,
        array $recordIds,
        int $chunkSize = 200,
    ): array {
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safePk = SqlIdentifierValidator::quote($primaryKey);
        $selectSql = implode(', ', $selectExpressions);
        $rowsById = [];
        foreach (array_chunk($recordIds, max(1, $chunkSize)) as $chunk) {
            $placeholders = [];
            foreach ($chunk as $idx => $id) {
                $placeholders[':sec_id_' . $idx] = $id;
            }
            $inSql = implode(', ', array_keys($placeholders));
            $stmt = $this->pdo->prepare(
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

    /** {@inheritdoc} */
    public function countOtherDefaults(
        string $tableName,
        string $primaryKey,
        int $excludeId,
        string $activeClause,
        string $typeCondition,
        array $typeParams,
    ): int {
        $table = SqlIdentifierValidator::quote($tableName);
        $pk = SqlIdentifierValidator::quote($primaryKey);
        $lock = $this->resolveForUpdateSuffix();
        $sql = $typeCondition !== ''
            ? "SELECT COUNT(*) FROM {$table} WHERE {$typeCondition} "
                . "AND `is_default` = 1{$activeClause} AND {$pk} != :id{$lock}"
            : "SELECT COUNT(*) FROM {$table} WHERE `is_default` = 1{$activeClause} AND {$pk} != :id{$lock}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($typeParams + [':id' => $excludeId]);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function clearOtherFlagValues(
        string $tableName,
        string $primaryKey,
        int $keepId,
        string $flagColumn,
        string $typeCondition,
        array $typeParams,
    ): void {
        $table = SqlIdentifierValidator::quote($tableName);
        $pk = SqlIdentifierValidator::quote($primaryKey);
        $flagCol = SqlIdentifierValidator::quote($flagColumn);
        $lock = $this->resolveForUpdateSuffix();
        if ($lock !== '') {
            $lockSql = $typeCondition !== ''
                ? "SELECT {$pk} FROM {$table} WHERE {$typeCondition}{$lock}"
                : "SELECT {$pk} FROM {$table}{$lock}";
            $this->pdo->prepare($lockSql)->execute($typeParams);
        }
        $sql = $typeCondition !== ''
            ? "UPDATE {$table} SET {$flagCol} = 0 WHERE {$typeCondition} AND {$pk} != :id AND {$flagCol} != 0"
            : "UPDATE {$table} SET {$flagCol} = 0 WHERE {$pk} != :id AND {$flagCol} != 0";
        $this->pdo->prepare($sql)->execute($typeParams + [':id' => $keepId]);
    }

    /** {@inheritdoc} */
    public function promoteReplacementDefaultCandidate(
        string $tableName,
        string $primaryKey,
        string $activeClause,
        string $typeCondition,
        array $typeParams,
    ): void {
        $table = SqlIdentifierValidator::quote($tableName);
        $pk = SqlIdentifierValidator::quote($primaryKey);
        $where = $typeCondition !== '' ? 'WHERE ' . $typeCondition : 'WHERE 1 = 1';
        $lock = $this->resolveForUpdateSuffix();
        $stmt = $this->pdo->prepare(
            "SELECT {$pk} AS `cid`, `is_default` FROM {$table} {$where}{$activeClause} "
            . "ORDER BY `is_default` DESC, {$pk} ASC LIMIT 1{$lock}"
        );
        $stmt->execute($typeParams);
        /** @var array<string, mixed>|false $candidate */
        $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($candidate) || (int) ($candidate['is_default'] ?? 0) === 1) {
            return;
        }
        $nextId = (int) ($candidate['cid'] ?? 0);
        if ($nextId > 0) {
            $this->pdo->prepare("UPDATE {$table} SET `is_default` = 1 WHERE {$pk} = :id")
                ->execute([':id' => $nextId]);
        }
    }

    private function resolveForUpdateSuffix(): string
    {
        try {
            return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        } catch (PDOException) {
            return '';
        }
    }
}
