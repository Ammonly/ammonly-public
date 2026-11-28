<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Queue\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use DateTimeImmutable;
use Error;
use Exception;
use PDO;

/**
 * Picklist Value Asynchronous Reassignment and Deletion Handler.
 *
 * Scans all database modules and fields associated with the picklist,
 * atomically updates existing records within the active tier, and deletes the old picklist value.
 *
 * @package App\Modules\Automation\Queue\Application\Handler
 */
final readonly class PicklistValueReassignHandler implements JobHandlerInterface
{
    public const string JOB_TYPE = 'picklist_value_reassign';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null
    ) {
        $raw = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($raw);
    }

    /** {@inheritdoc} */
    public function supports(): string
    {
        return self::JOB_TYPE;
    }

    /** {@inheritdoc} */
    public function handle(QueueJob $job, QueueRepositoryInterface $queueRepository): string
    {
        $payload = $job->getPayload();
        if (!$this->isAuthorized($job, $payload)) {
            return 'Access denied for picklist value reassignment.';
        }
        $picklistId = (int) ($payload['picklist_id'] ?? 0);
        $oldValueId = (int) ($payload['old_value_id'] ?? 0);
        $newValueId = isset($payload['new_value_id']) ? (int) $payload['new_value_id'] : null;
        $oldValCode = isset($payload['old_value_code']) ? (string) $payload['old_value_code'] : null;
        $newValCode = isset($payload['new_value_code']) ? (string) $payload['new_value_code'] : null;

        $targetFields = $this->findReferencingFields($picklistId);
        $totalFields = count($targetFields);
        $processedCount = 0;
        $totalUpdatedRows = 0;
        $queueRepository->updateProgress($job->getId(), 0, max(1, $totalFields), new DateTimeImmutable());

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            foreach ($targetFields as $field) {
                $totalUpdatedRows += $this->reassignInTable(
                    (string) $field['table_name'],
                    (string) $field['field_key'],
                    $oldValueId,
                    $newValueId,
                    $oldValCode,
                    $newValCode
                );
                $processedCount++;
                $queueRepository->updateProgress(
                    $job->getId(), $processedCount, max(1, $totalFields), new DateTimeImmutable()
                );
            }
            $this->deletePicklistValueRecord($oldValueId);
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Exception|Error $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return sprintf(
            'Reassigned %d records across %d tables and deleted picklist value #%d.',
            $totalUpdatedRows,
            $totalFields,
            $oldValueId
        );
    }

    /** @param array<string, mixed> $payload */
    private function isAuthorized(QueueJob $job, array $payload): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }
        $ctx = $payload['permission_context'] ?? null;
        if (!$ctx instanceof PermissionContext) {
            $actorId = (int) ($payload['actor_user_id'] ?? $payload['user_id'] ?? $job->createdBy);
            if ($actorId <= 0) {
                return false;
            }
            $ctx = new PermissionContext($actorId, '127.0.0.1', false, true);
        }

        return $this->permissionGuard->canAction($ctx, 'edit', 'picklists');
    }

    /**
     * @return array<int, array{table_name: string, field_key: string}>
     */
    private function findReferencingFields(int $picklistId): array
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

        /** @var array<int, array{table_name: string, field_key: string}> */
        return (array) $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function reassignInTable(
        string $tableName,
        string $columnName,
        int $oldId,
        ?int $newId,
        ?string $oldCode,
        ?string $newCode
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
