<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableWriter;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\Merge\RecordMergeRelationRelinker;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Shared\Utils\JsonArrayHelper;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Universal Record Merge Engine across all CRUD modules with strict BOLA and privilege guards.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class UniversalRecordMergeService
{
    private const array ALLOWED_OVERRIDES = [
        'subject', 'description', 'priority', 'category', 'email', 'phone', 'contract_id',
    ];

    private const array FORBIDDEN_PRIVILEGE_OVERRIDES = [
        ...RecordSecurityRowReader::SECURITY_COLUMNS,
        'password', 'password_hash', 'profile_id', 'access_id', 'created_at',
        'is_locked', 'locked_by', 'locked_at', 'tier_id', 'mfa_secret', 'api_key', 'token_hash',
    ];

    private ?PermissionGuard $permissionGuard;
    private RecordMergeRelationRelinker $relinker;

    public function __construct(
        private PDO $pdo,
        ?PermissionGuard $permissionGuard = null,
        ?RecordMergeRelationRelinker $relinker = null,
    ) {
        $this->permissionGuard = $permissionGuard;
        $this->relinker = $relinker ?? new RecordMergeRelationRelinker($pdo);
    }

    /**
     * @param array<int, int>      $mergedIds
     * @param array<string, mixed> $fieldOverrides
     * @return array{master_id: int, merged_ids: array<int, int>, relinked_relations: int}
     */
    public function mergeRecords(
        string $moduleName,
        string $tableName,
        int $masterId,
        array $mergedIds,
        PermissionContext $context,
        array $fieldOverrides = [],
    ): array {
        SqlIdentifierValidator::assertIdentifier($tableName);
        $this->assertCanExecuteMerge($moduleName, $context);

        $cleanMergedIds = array_values(array_unique(array_filter(
            array_map('intval', $mergedIds),
            static fn(int $id): bool => $id > 0 && $id !== $masterId
        )));
        if ($masterId <= 0 || $cleanMergedIds === []) {
            throw new InvalidArgumentException(
                'At least one source record distinct from the master record is required.'
            );
        }

        $validatedOverrides = $this->validateFieldOverrides($moduleName, $tableName, $fieldOverrides, $context);
        $isHelpdesk = str_starts_with($tableName, AppTier::helpdesk()->prefix())
            || TierAccessPolicy::hasCompanyIsolationForContext($context);
        $masterRow = $this->loadValidatedMasterRow($moduleName, $tableName, $masterId, $isHelpdesk, $context);
        $sourceRows = $this->loadValidatedSourceRows(
            $moduleName, $tableName, $cleanMergedIds, $masterRow, $isHelpdesk, $context
        );

        $ownTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            $relinkedCount = 0;
            $tierPrefix = TierRegistry::extractTablePrefix(strtolower((string) ($tableName))) ?? '';
            $moduleId = $this->relinker->resolveModuleId($moduleName, $tableName);

            foreach ($cleanMergedIds as $sourceId) {
                $relinkedCount += $this->relinker->relinkAllForSource(
                    $moduleName, $tableName, $tierPrefix, $moduleId, $masterId, $sourceId
                );
                $this->softDeleteSourceRecord($tableName, $sourceId);
            }

            $this->mergeTagsAndCoOwnersJson($tableName, $masterId, $masterRow, $sourceRows, $validatedOverrides);
            $this->recalculateTicketSpentHoursIfApplicable(
                $tableName, $tierPrefix, $masterId, $cleanMergedIds, $context
            );

            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return [
                'master_id'          => $masterId,
                'merged_ids'         => $cleanMergedIds,
                'relinked_relations' => $relinkedCount,
            ];
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function assertCanExecuteMerge(string $moduleName, PermissionContext $context): void
    {
        if (
            !$context->isAuthenticated()
            || $this->permissionGuard === null
            || !$this->permissionGuard->canView($context, $moduleName, $moduleName)
            || !$this->permissionGuard->canAction($context, 'merge_records', $moduleName)
        ) {
            throw new PermissionDeniedException('You do not have permission to merge records in this module.');
        }
        $this->permissionGuard->assertActionMfaStepUp($context, 'merge_records', $moduleName);
        $this->permissionGuard->assertOperationMfaStepUp($context, $moduleName, 'edit');
        $this->permissionGuard->assertOperationMfaStepUp($context, $moduleName, 'delete');
    }

    /** @return array<string, mixed> */
    private function loadValidatedMasterRow(
        string $moduleName, string $tableName, int $masterId, bool $isHelpdesk, PermissionContext $context
    ): array {
        $masterRow = $this->fetchRecord($tableName, $masterId);
        if ($masterRow === null || (int) ($masterRow['special_access'] ?? 1) !== 1) {
            throw new InvalidArgumentException('Master record does not exist or is unavailable.');
        }
        $this->assertRecordMutableAndUnlocked($moduleName, $masterRow, $context, false);
        if (
            $isHelpdesk
            && $context->actorCompanyId !== null
            && isset($masterRow['company_id'])
            && (int) $masterRow['company_id'] !== $context->actorCompanyId
        ) {
            throw new PermissionDeniedException('Cross-company master record access denied.');
        }

        return $masterRow;
    }

    /**
     * @param list<int>            $cleanMergedIds
     * @param array<string, mixed> $masterRow
     * @return array<int, array<string, mixed>>
     */
    private function loadValidatedSourceRows(
        string $moduleName, string $tableName, array $cleanMergedIds,
        array $masterRow, bool $isHelpdesk, PermissionContext $context
    ): array {
        $sourceRows = [];
        foreach ($cleanMergedIds as $sourceId) {
            $row = $this->fetchRecord($tableName, $sourceId);
            if ($row === null || (int) ($row['special_access'] ?? 1) !== 1) {
                throw new InvalidArgumentException(sprintf('Source record #%d does not exist.', $sourceId));
            }
            $this->assertRecordMutableAndUnlocked($moduleName, $row, $context, true);
            if ($isHelpdesk && !$this->hasSameHelpdeskCompany($masterRow, $row, $context)) {
                throw new PermissionDeniedException('Cross-company record merge is forbidden in Helpdesk tier.');
            }
            $sourceRows[$sourceId] = $row;
        }

        return $sourceRows;
    }

    /** @param array<string, mixed> $record */
    private function assertRecordMutableAndUnlocked(
        string $moduleName, array $record, PermissionContext $context, bool $requireDelete
    ): void {
        if ((int) ($record['is_locked'] ?? 0) === 1 || (int) ($record['is_system'] ?? 0) === 1) {
            throw new PermissionDeniedException('Locked or system records cannot be merged.');
        }

        $subject = $record + ['module_name' => $moduleName];
        if ($this->permissionGuard === null || !$this->permissionGuard->canRecord($context, $subject, 'edit')) {
            throw new PermissionDeniedException('Edit permission denied for merge target record.');
        }
        if ($requireDelete && !$this->permissionGuard->canRecord($context, $subject, 'delete')) {
            throw new PermissionDeniedException('Delete permission denied for source merge record.');
        }
    }

    /**
     * @param array<string, mixed> $masterRow
     * @param array<string, mixed> $sourceRow
     */
    private function hasSameHelpdeskCompany(array $masterRow, array $sourceRow, PermissionContext $context): bool
    {
        if (!array_key_exists('company_id', $masterRow) && !array_key_exists('company_id', $sourceRow)) {
            return true;
        }
        $masterCompany = isset($masterRow['company_id']) ? (int) $masterRow['company_id'] : 0;
        $sourceCompany = isset($sourceRow['company_id']) ? (int) $sourceRow['company_id'] : 0;
        if ($masterCompany !== $sourceCompany) {
            return false;
        }

        return $context->actorCompanyId === null || $sourceCompany === $context->actorCompanyId;
    }

    /**
     * @param array<string, mixed> $fieldOverrides
     * @return array<string, mixed>
     */
    private function validateFieldOverrides(
        string $moduleName, string $tableName, array $fieldOverrides, PermissionContext $context
    ): array {
        $validated = [];
        foreach ($fieldOverrides as $rawCol => $val) {
            $col = trim((string) $rawCol);
            if ($col === '') {
                continue;
            }
            if (in_array(strtolower($col), self::FORBIDDEN_PRIVILEGE_OVERRIDES, true)) {
                throw new PermissionDeniedException(sprintf('Field "%s" cannot be overridden during merge.', $col));
            }
            if (!in_array($col, self::ALLOWED_OVERRIDES, true)) {
                continue;
            }
            if (
                $this->permissionGuard === null
                || !$this->permissionGuard->canField($context, $moduleName, $col, 'write')
            ) {
                throw new PermissionDeniedException(sprintf('Write permission denied for override field "%s".', $col));
            }
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $col)) {
                $validated[$col] = $val;
            }
        }

        return $validated;
    }

    private function softDeleteSourceRecord(string $tableName, int $sourceId): void
    {
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'special_access')) {
            return;
        }
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $hasParent = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'parent_id');
        $parentClear = $hasParent ? ', `parent_id` = NULL' : '';
        $this->pdo->prepare("UPDATE {$safeTable} SET `special_access` = 3{$parentClear} WHERE `id` = :id")
            ->execute([':id' => $sourceId]);
    }

    /**
     * @param array<string, mixed>              $masterRow
     * @param array<int, array<string, mixed>>  $sourceRows
     * @param array<string, mixed>              $validatedOverrides
     */
    private function mergeTagsAndCoOwnersJson(
        string $tableName,
        int $masterId,
        array $masterRow,
        array $sourceRows,
        array $validatedOverrides = [],
    ): void {
        $updates = [];
        $params = [':id' => $masterId];
        foreach ($validatedOverrides as $col => $val) {
            $safeCol = SqlIdentifierValidator::quote($col);
            $updates[] = "{$safeCol} = :ov_{$col}";
            $params[":ov_{$col}"] = $val;
        }
        $co = [];
        foreach ([$masterRow, ...$sourceRows] as $row) {
            $owners = RecordCapabilityEvaluator::extractCoOwnerNamespaces($row['co_owners'] ?? null);
            $structures = array_map(static fn(int $id): string => 'struct_' . $id, $owners['structures']);
            $co = [...$co, ...$owners['users'], ...$structures];
        }
        $mergedCoOwners = array_values(array_unique($co, SORT_REGULAR));
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'tags')) {
            $tags = $this->parseStringArray($masterRow['tags'] ?? null);
            foreach ($sourceRows as $src) {
                $tags = array_merge($tags, $this->parseStringArray($src['tags'] ?? null));
            }
            $uniqueTags = array_values(array_unique($tags));
            $updates[] = '`tags` = :tags';
            $params[':tags'] = $uniqueTags !== [] ? json_encode($uniqueTags) : null;
        }
        if ($updates !== []) {
            $safeTable = SqlIdentifierValidator::quote($tableName);
            $this->pdo->prepare(sprintf('UPDATE %s SET %s WHERE `id` = :id', $safeTable, implode(', ', $updates)))
                ->execute($params);
        }
        (new CoOwnerTableWriter($this->pdo))->replaceForRecordsTable($tableName, $masterId, $mergedCoOwners);
    }

    /** @param array<int, int> $mergedIds */
    private function recalculateTicketSpentHoursIfApplicable(
        string $tableName,
        string $tierPrefix,
        int $masterId,
        array $mergedIds,
        PermissionContext $context,
    ): void {
        if (!str_ends_with($tableName, 'mod_tickets_records')) {
            return;
        }
        $prefix = $tierPrefix !== '' ? $tierPrefix : AppTier::crm()->prefix();
        $wtTable = $prefix . 'mod_work_time_records';
        $safeTable = SqlIdentifierValidator::quote($tableName);
        if (
            SqlIdentifierValidator::isValid($wtTable)
            && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'spent_hours')
            && SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, 'hours_spent')
        ) {
            $safeWt = SqlIdentifierValidator::quote($wtTable);
            $stmt = $this->pdo->prepare(
                "SELECT COALESCE(SUM(`hours_spent`), 0) FROM {$safeWt} "
                . 'WHERE `ticket_id` = :tid AND `special_access` = 1'
            );
            $stmt->execute([':tid' => $masterId]);
            $this->pdo->prepare("UPDATE {$safeTable} SET `spent_hours` = :s WHERE `id` = :id")
                ->execute([':s' => round((float) $stmt->fetchColumn(), 2), ':id' => $masterId]);
        }
        $cmtTable = $prefix . 'mod_comments_records';
        if (
            $mergedIds !== []
            && SqlIdentifierValidator::isValid($cmtTable)
            && SqlTableSchemaHelper::hasColumn($this->pdo, $cmtTable, 'ticket_id')
        ) {
            $safeCmt = SqlIdentifierValidator::quote($cmtTable);
            $this->pdo->prepare(
                "INSERT INTO {$safeCmt} (`ticket_id`, `content`, `created_by`, `owner`, `special_access`) "
                . 'VALUES (:tid, :cnt, :cb, :own, 1)'
            )->execute([
                ':tid' => $masterId,
                ':cnt' => '[System] Merged records: #' . implode(', #', $mergedIds),
                ':cb'  => $context->getAuditActorUserId(),
                ':own' => $context->actorUserId,
            ]);
        }
    }

    /** @return array<string, mixed>|null */
    private function fetchRecord(string $tableName, int $recordId): ?array
    {
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName));
        if ($cols === []) {
            return null;
        }
        $extra = array_values(array_diff($cols, RecordSecurityRowReader::SECURITY_COLUMNS));

        return (new RecordSecurityRowReader())->fetch($this->pdo, $tableName, $recordId, $extra);
    }

    /** @return list<string> */
    private function parseStringArray(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : [];
        if (is_string($raw) && trim($raw) !== '') {
            $list = JsonArrayHelper::decode($raw);
        }

        return array_values(array_filter(array_map('strval', $list)));
    }
}
