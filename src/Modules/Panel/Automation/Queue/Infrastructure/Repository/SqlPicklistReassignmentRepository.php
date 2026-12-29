<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Queue\Domain\Repository\PicklistReassignmentRepositoryInterface;
use Error;
use Exception;
use PDO;

/**
 * PDO-backed transactional repository reassigning picklist references strictly within the active tier prefix.
 *
 * @package App\Modules\Panel\Automation\Queue\Infrastructure\Repository
 */
final readonly class SqlPicklistReassignmentRepository implements PicklistReassignmentRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $raw = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($raw);
    }

    /** {@inheritdoc} */
    public function findReferencingFields(int $picklistId): array
    {
        $fieldsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $modulesTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');

        $sql = "SELECT m.`table_name`, f.`field_key`
                FROM {$fieldsTable} f
                JOIN {$modulesTable} m ON f.`module_id` = m.`id`
                WHERE f.`picklist_id` = :picklist_id
                  AND m.`table_name` IS NOT NULL";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':picklist_id', $picklistId, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array{table_name: string, field_key: string}> */
        return array_values((array) $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** {@inheritdoc} */
    public function reassignAndDeleteAtomically(
        array $targetFields,
        int $oldValueId,
        ?int $newValueId,
        ?string $oldCode,
        ?string $newCode,
        ?callable $onFieldProcessed = null,
    ): int {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        $processedCount = 0;
        $totalUpdatedRows = 0;
        try {
            foreach ($targetFields as $field) {
                $totalUpdatedRows += $this->reassignInSingleTable(
                    (string) ($field['table_name'] ?? ''),
                    (string) ($field['field_key'] ?? ''),
                    $oldValueId,
                    $newValueId,
                    $oldCode,
                    $newCode
                );
                $processedCount++;
                if ($onFieldProcessed !== null) {
                    $onFieldProcessed($processedCount);
                }
            }
            $this->deletePicklistValueRecord($oldValueId);
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Exception | Error $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $totalUpdatedRows;
    }

    private function reassignInSingleTable(
        string $tableName,
        string $columnName,
        int $oldId,
        ?int $newId,
        ?string $oldCode,
        ?string $newCode,
    ): int {
        if (
            !SqlIdentifierValidator::isValid($tableName)
            || !str_starts_with($tableName, $this->tablePrefix)
            || !SqlIdentifierValidator::isValid($columnName)
        ) {
            return 0;
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $quotedCol = SqlIdentifierValidator::quote($columnName);
        $updated = 0;

        if ($oldCode !== null && $oldCode !== '') {
            $stmtCode = $this->pdo->prepare(
                "UPDATE {$quotedTable} SET {$quotedCol} = :new_code WHERE {$quotedCol} = :old_code"
            );
            $stmtCode->execute([':new_code' => $newCode ?? '', ':old_code' => $oldCode]);
            $updated += $stmtCode->rowCount();
        }
        if ($oldId > 0) {
            $idFallback = $newId !== null ? (string) $newId : '';
            $replacement = ($newCode !== null && $newCode !== '') ? $newCode : $idFallback;
            $stmtId = $this->pdo->prepare(
                "UPDATE {$quotedTable} SET {$quotedCol} = :new_val WHERE {$quotedCol} = :old_id"
            );
            $stmtId->execute([':new_val' => $replacement, ':old_id' => (string) $oldId]);
            $updated += $stmtId->rowCount();
        }

        return $updated;
    }

    private function deletePicklistValueRecord(int $valueId): void
    {
        $valTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_picklist_value_records');
        $stmt = $this->pdo->prepare("DELETE FROM {$valTable} WHERE `id` = :id");
        $stmt->bindValue(':id', $valueId, PDO::PARAM_INT);
        $stmt->execute();
    }
}
