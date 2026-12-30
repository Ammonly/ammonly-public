<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;
use PDO;
use App\Core\Engine\Application\Security\{CrossTierBoundaryGuard, PermissionGuard};
use App\Core\Engine\Domain\Event\{RecordDeletedEvent, RecordUpdatedEvent};
use App\Core\Engine\Domain\Exception\{PermissionDeniedException, ValidationException};
use App\Core\Engine\Domain\Model\{FieldMetadata, ModuleMetadata, PermissionContext, SpecialAccess};
use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Service\WorkflowEngineInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Queue\Application\Handler\BulkActionJobHandler;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Validates and executes mass operations in database with per-record CBAC/BOLA, declarative state-lock
 * enforcement, before-persist workflow hooks, and post-persist audit events.
 */
final class BulkActionService
{
    private BulkActionSqlExecutor $sqlExecutor;
    private string $tablePrefix;

    public function __construct(
        private ?QueueRepositoryInterface $queueRepository = null,
        private ?MetadataRepositoryInterface $metadataRepository = null,
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?BulkActionSqlExecutor $sqlExecutor = null,
        private ?PermissionGuard $defaultGuard = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?WorkflowEngineInterface $workflowEngine = null,
        private ?BusinessRecordStateLockGuard $stateLockGuard = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->sqlExecutor = $sqlExecutor ?? new BulkActionSqlExecutor($this->pdo, $this->tablePrefix);
    }

    public function getBulkEditLimit(): int
    {
        return $this->sqlExecutor->getBulkEditLimit();
    }

    /** @param array<int, int|string> $recordIds @param array<string, mixed> $updates @return array<string, mixed> */
    public function executeBulkAction(
        string $moduleName, string $actionType, array $recordIds, array $updates = [],
        int $userId = 1, ?PermissionContext $context = null, ?PermissionGuard $guard = null
    ): array {
        $this->assertAllowedAction($actionType);
        $cleanRecordIds = $this->sanitizeRecordIds($recordIds);
        if ($this->metadataRepository === null) {
            throw new InvalidArgumentException('Metadata repository is required for bulk action.');
        }
        if ($this->pdo === null) {
            throw new InvalidArgumentException('Database connection is required for synchronous bulk action.');
        }
        $activeGuard = $this->assertAuthenticatedGuard($moduleName, $context, $guard);
        assert($context instanceof PermissionContext);
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);

        $module = $this->resolveScopedModule($moduleName, $this->metadataRepository->findModule($moduleName), $context);
        $fields = $this->metadataRepository->findFields($module->id);
        $requiredAction = $actionType === 'bulk_delete' ? 'delete' : 'update';
        $this->assertModuleBulkWriteCapability($module, $context, $activeGuard, $actionType, $requiredAction);
        $this->assertBulkMfaStepUp($activeGuard, $context, $moduleName, $module->name, $actionType, $requiredAction);
        $safeUpdates = $actionType === 'bulk_edit'
            ? $this->filterAuthorizedBulkUpdates($module, $fields, $updates, $context, $activeGuard)
            : $updates;

        $totalRequested = count($cleanRecordIds);
        $limit = $this->getBulkEditLimit();
        $targetIds = $totalRequested > $limit ? array_slice($cleanRecordIds, 0, $limit) : $cleanRecordIds;

        $snapshots = $this->assertRecordsUnlockedAndAuthorized(
            $module, $fields, $actionType, $targetIds, $safeUpdates, $context, $activeGuard
        );

        $affectedCount = $this->sqlExecutor->applyActionToRecords(
            $module->tableName, $actionType, $targetIds, $safeUpdates, $context, $module, $activeGuard
        );
        if ($affectedCount > 0) {
            $this->dispatchBulkAuditEvents($module, $actionType, $snapshots, $safeUpdates, $context);
        }

        $message = $totalRequested > $limit
            ? sprintf(
                'Updated %d records (operation was constrained to limit %d of %d requested).',
                $affectedCount, $limit, $totalRequested
            )
            : sprintf('Successfully updated %d records.', $affectedCount);

        return [
            'success'          => true,
            'module'           => $module->name,
            'action'           => $actionType,
            'user_id'          => $userId,
            'total_requested'  => $totalRequested,
            'limit'            => $limit,
            'total_records'    => count($targetIds),
            'updated_records'  => $affectedCount,
            'affected_records' => $affectedCount,
            'message'          => $message,
        ];
    }

    /** @param array<int, int|string> $recordIds @param array<string, mixed> $updates @return array<string, mixed> */
    public function enqueueBulkAction(
        string $moduleName, string $actionType, array $recordIds, array $updates = [],
        int $userId = 1, ?PermissionContext $context = null, ?PermissionGuard $guard = null
    ): array {
        $this->assertAllowedAction($actionType);
        $cleanRecordIds = $this->sanitizeRecordIds($recordIds);
        if ($this->metadataRepository === null || $this->queueRepository === null) {
            throw new InvalidArgumentException('Metadata and queue repositories are required to enqueue action.');
        }
        $activeGuard = $this->assertAuthenticatedGuard($moduleName, $context, $guard);
        assert($context instanceof PermissionContext);
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);

        $module = $this->metadataRepository->findModule($moduleName);
        $fields = $this->metadataRepository->findFields($module->id);
        $requiredAction = $actionType === 'bulk_delete' ? 'delete' : 'update';
        $this->assertModuleBulkWriteCapability($module, $context, $activeGuard, $actionType, $requiredAction);
        $this->assertBulkMfaStepUp($activeGuard, $context, $moduleName, $module->name, $actionType, $requiredAction);
        $safeUpdates = $actionType === 'bulk_edit'
            ? $this->filterAuthorizedBulkUpdates($module, $fields, $updates, $context, $activeGuard)
            : $updates;
        if ($actionType === 'bulk_edit' && $safeUpdates !== []) {
            $this->assertTransitionPermission($module->name, [], $safeUpdates, $fields, $context, $activeGuard);
        }

        $totalCount = count($cleanRecordIds);
        $payload = [
            'module_name' => $module->name,
            'action'      => $actionType,
            'record_ids'  => $cleanRecordIds,
            'updates'     => $safeUpdates,
            'user_id'     => $context->actorUserId > 0 ? $context->actorUserId : $userId,
        ];
        $jobId = $this->queueRepository->enqueue(
            BulkActionJobHandler::JOB_TYPE,
            sprintf('Mass %s on %s (%d records)', $actionType, $module->label, $totalCount),
            $payload,
            $userId,
            $userId
        );

        return [
            'success'       => true,
            'job_id'        => $jobId,
            'module'        => $module->name,
            'action'        => $actionType,
            'total_records' => $totalCount,
            'message'       => sprintf(
                'Mass action "%s" on %d records queued successfully (#%d).',
                $actionType, $totalCount, $jobId
            ),
        ];
    }

    private function assertModuleBulkWriteCapability(
        ModuleMetadata $module, PermissionContext $ctx, PermissionGuard $guard, string $actionType, string $reqAction,
    ): void {
        $guard->assertReadAccess($module, $ctx);
        $cap = $reqAction === 'delete' ? 'delete' : 'edit';
        $allowed = $module->isWritable() && (
            $guard->canAction($ctx, $cap, $module->name)
            || ($actionType === 'bulk_edit' && $guard->canAction($ctx, 'bulk_edit', $module->name))
            || ($actionType === 'bulk_delete' && $guard->canAction($ctx, 'bulk_delete', $module->name))
        );
        if (!$allowed) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
    }

    private function assertBulkMfaStepUp(
        PermissionGuard $guard, PermissionContext $ctx, string $modName,
        string $resolvedMod, string $actionType, string $reqAction,
    ): void {
        if (in_array($actionType, ['bulk_archive', 'bulk_restore'], true)) {
            $guard->assertActionMfaStepUp($ctx, 'modify_special_access', $modName);
        }
        $guard->assertOperationMfaStepUp($ctx, $modName, $reqAction, $resolvedMod);
    }

    private function assertAuthenticatedGuard(
        string $moduleName, ?PermissionContext $context, ?PermissionGuard $guard,
    ): PermissionGuard {
        $activeGuard = $guard ?? $this->defaultGuard;
        if ($context === null || !$context->isAuthenticated() || $activeGuard === null) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        return $activeGuard;
    }

    private function resolveScopedModule(
        string $moduleName, ModuleMetadata $module, PermissionContext $context,
    ): ModuleMetadata {
        $levelResolver = new SystemLevelResolver($this->pdo, $this->tablePrefix);
        if (!$module->isPanelManaged() && !$levelResolver->isLevelScopedModule($moduleName)) {
            return $module;
        }
        $tier = AppTier::tryFromTierId($context->actorTierId);
        $actorLevel = ($context->actorTierId === 1 || $tier === null) ? '' : $tier->value;

        return $module->withTableName($levelResolver->resolveTableName($module, $actorLevel));
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, int|string>    $targetIds
     * @param array<string, mixed>      $safeUpdates
     * @return array<int, array<string, mixed>>
     */
    private function assertRecordsUnlockedAndAuthorized(
        ModuleMetadata $module, array $fields, string $actionType, array $targetIds,
        array $safeUpdates, PermissionContext $context, PermissionGuard $guard,
    ): array {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($module->tableName)) {
            return [];
        }
        $extraCols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $module->tableName));
        $rows = (new RecordSecurityRowReader())->fetchBatch($this->pdo, $module->tableName, $targetIds, $extraCols);
        $lockGuard = $this->stateLockGuard ?? new BusinessRecordStateLockGuard($this->pdo, $this->tablePrefix);
        $recordOp = $actionType === 'bulk_delete' ? 'delete' : 'edit';
        $lockOp = match ($actionType) {
            'bulk_delete' => 'delete',
            'bulk_archive', 'bulk_restore' => 'edit_state',
            default => 'edit',
        };
        $hookPhase = $actionType === 'bulk_delete' ? 'before_delete' : 'before_update';

        $eligible = [];
        foreach ($rows as $id => $row) {
            if (!empty($row['is_system'])) {
                continue;
            }
            if (!$guard->canRecord($context, $row + ['module_name' => $module->name], $recordOp)) {
                throw new PermissionDeniedException(sprintf(
                    'Insufficient record permissions for #%d in module "%s".', $id, $module->name
                ));
            }
            $reason = $lockGuard->detectMutationBlockReason(
                $module->name, $row, $lockOp, $safeUpdates, $fields, $context, $guard
            );
            $this->throwIfLockReasonPresent($module->name, $id, $reason);
            if ($this->workflowEngine !== null) {
                $hookPayload = $actionType === 'bulk_edit' ? $safeUpdates : $this->buildStatusPayload($actionType);
                $this->workflowEngine->executeBeforeHook($module->name, $hookPhase, $hookPayload, $row, $context);
            }
            $eligible[$id] = $row;
        }

        return $eligible;
    }

    /**
     * @param array<string, mixed>      $snapshot
     * @param array<string, mixed>      $updates
     * @param array<int, FieldMetadata> $fields
     */
    private function assertTransitionPermission(
        string $moduleName,
        array $snapshot,
        array $updates,
        array $fields,
        PermissionContext $context,
        PermissionGuard $guard
    ): void {
        $lockGuard = $this->stateLockGuard ?? new BusinessRecordStateLockGuard($this->pdo, $this->tablePrefix);
        $reason = $lockGuard->detectMutationBlockReason(
            $moduleName, $snapshot, 'create', $updates, $fields, $context, $guard
        );
        $this->throwIfLockReasonPresent($moduleName, 0, $reason);
    }

    private function throwIfLockReasonPresent(string $moduleName, int $recordId, ?string $reason): void
    {
        if ($reason === null) {
            return;
        }
        if (
            str_starts_with($reason, 'STATUS_TRANSITION_PERMISSION_DENIED:')
            || str_starts_with($reason, 'STATUS_UNLOCK_PERMISSION_DENIED:')
        ) {
            throw new PermissionDeniedException(sprintf('Status transition denied (%s).', $reason));
        }
        throw new ValidationException([
            '_state_lock' => sprintf(
                'Record #%d in module "%s" cannot be modified (%s).',
                $recordId,
                $moduleName,
                $reason
            ),
        ]);
    }

    /** @return array<string, int> */
    private function buildStatusPayload(string $actionType): array
    {
        return match ($actionType) {
            'bulk_archive' => ['special_access' => SpecialAccess::ARCHIVED],
            'bulk_restore' => ['special_access' => SpecialAccess::AVAILABLE],
            'bulk_delete'  => ['special_access' => SpecialAccess::DELETED],
            default        => [],
        };
    }

    /** @param array<int, array<string, mixed>> $snapshots @param array<string, mixed> $safeUpdates */
    private function dispatchBulkAuditEvents(
        ModuleMetadata $module, string $actionType, array $snapshots, array $safeUpdates, PermissionContext $context
    ): void {
        if ($this->eventDispatcher === null || $snapshots === []) { return; }
        $effectiveUpdates = $actionType === 'bulk_edit' ? $safeUpdates : $this->buildStatusPayload($actionType);
        foreach ($snapshots as $id => $row) {
            if ($actionType === 'bulk_delete' && !array_key_exists('special_access', $row)) {
                $this->eventDispatcher->dispatch(new RecordDeletedEvent($module->name, $id, $row, $context));
                continue;
            }
            $diff = [];
            foreach ($effectiveUpdates as $col => $newVal) {
                $oldVal = $row[$col] ?? null;
                if ((string) $oldVal !== (string) $newVal) {
                    $diff[$col] = ['old' => $oldVal, 'new' => $newVal];
                }
            }
            if ($diff !== []) {
                $this->eventDispatcher->dispatch(new RecordUpdatedEvent($module->name, $id, $diff, $context));
            }
        }
    }

    private function assertAllowedAction(string $actionType): void
    {
        if (!in_array($actionType, ['bulk_edit', 'bulk_archive', 'bulk_restore', 'bulk_delete'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported bulk action type: "%s".', $actionType));
        }
    }

    /** @param array<int, mixed> $recordIds @return array<int, int|string> */
    private function sanitizeRecordIds(array $recordIds): array
    {
        $clean = array_values(array_unique(array_filter(
            $recordIds,
            static fn($id): bool => $id !== null && $id !== '' && (is_numeric($id) || is_string($id))
        )));
        if ($clean === []) {
            throw new InvalidArgumentException('No valid record IDs provided for mass action.');
        }
        return $clean;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $updates
     * @return array<string, mixed>
     */
    private function filterAuthorizedBulkUpdates(
        ModuleMetadata $module, array $fields, array $updates, PermissionContext $context, PermissionGuard $guard
    ): array {
        if ($updates === []) { return []; }
        $declared = [];
        foreach ($fields as $field) {
            if (!$field->isReadonly) { $declared[$field->fieldKey] = $field; }
        }
        $protected = array_flip(BulkActionSqlExecutor::PROTECTED_BULK_COLUMNS);
        $safe = [];
        foreach ($updates as $column => $value) {
            $col = (string) $column;
            $canWrite = !isset($protected[$col])
                && isset($declared[$col])
                && $guard->canField($context, $module->name, $col, 'write');
            if ($canWrite) {
                $safe[$col] = $value;
            }
        }
        return $safe;
    }
}
