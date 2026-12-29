<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineRelationPolymorphicRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOStatement;

/**
 * PDO-backed implementation of {@see EngineRelationPolymorphicRepositoryInterface}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineRelationPolymorphicRepository implements EngineRelationPolymorphicRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function upsertPolymorphicRelation(
        string $table,
        int $sourceRecordId,
        string $relationKey,
        int $targetModuleId,
        int $targetRecordId,
    ): void {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $keyCol = $this->resolveKeyColumnName($table);
        $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $sql = $isSqlite
            ? sprintf(
                'INSERT INTO %1$s (`record_id`, `%2$s`, `target_module_id`, `target_record_id`) '
                . 'VALUES (:src_rec, :rel_key, :tgt_mod, :tgt_rec) ON CONFLICT(`record_id`, `%2$s`) DO UPDATE SET '
                . '`target_module_id` = excluded.`target_module_id`, `target_record_id` = excluded.`target_record_id`',
                $quotedTable,
                $keyCol
            )
            : sprintf(
                'INSERT INTO %1$s (`record_id`, `%2$s`, `target_module_id`, `target_record_id`) '
                . 'VALUES (:src_rec, :rel_key, :tgt_mod, :tgt_rec) ON DUPLICATE KEY UPDATE '
                . '`target_module_id` = VALUES(`target_module_id`), `target_record_id` = VALUES(`target_record_id`)',
                $quotedTable,
                $keyCol
            );
        $stmt = $this->pdo->prepare($sql);
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([
                ':src_rec' => $sourceRecordId,
                ':rel_key' => $relationKey,
                ':tgt_mod' => $targetModuleId,
                ':tgt_rec' => $targetRecordId,
            ]);
        }
    }

    /** {@inheritdoc} */
    public function deletePolymorphicRelation(string $table, int $sourceRecordId, string $relationKey): void
    {
        $sql = sprintf(
            'DELETE FROM %s WHERE `record_id` = :src_rec AND `%s` = :rel_key',
            SqlIdentifierValidator::quote($table),
            $this->resolveKeyColumnName($table)
        );
        $stmt = $this->pdo->prepare($sql);
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([':src_rec' => $sourceRecordId, ':rel_key' => $relationKey]);
        }
    }

    /** {@inheritdoc} */
    public function deleteAllPolymorphicRelationsForRecord(string $table, int $sourceRecordId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . SqlIdentifierValidator::quote($table) . ' WHERE `record_id` = :r');
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([':r' => $sourceRecordId]);
        }
    }

    /** {@inheritdoc} */
    public function batchFetchPolymorphicRelations(string $table, array $cleanIds): array
    {
        if ($cleanIds === []) {
            return [];
        }
        $keyCol = $this->resolveKeyColumnName($table);
        $inPlaceholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $sql = sprintf(
            'SELECT `record_id`, `%2$s` AS `rel_key`, `target_module_id`, `target_record_id` '
            . 'FROM %1$s WHERE `record_id` IN (%3$s)',
            SqlIdentifierValidator::quote($table),
            $keyCol,
            $inPlaceholders
        );

        $stmt = $this->pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement || !$stmt->execute($cleanIds)) {
            return [];
        }

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $recId = (int) ($row['record_id'] ?? 0);
            $relKey = (string) ($row['rel_key'] ?? '');
            if ($recId > 0 && $relKey !== '') {
                $result[$recId][$relKey] = [
                    'target_module_id' => (int) ($row['target_module_id'] ?? 0),
                    'target_record_id' => (int) ($row['target_record_id'] ?? 0),
                ];
            }
        }

        return $result;
    }

    private function resolveKeyColumnName(string $table): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);

        return isset($cols['relation_key']) && !isset($cols['field_key']) ? 'relation_key' : 'field_key';
    }
}
