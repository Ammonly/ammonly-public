<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Queue\Application\Handler\BulkActionJobHandler;
use App\Modules\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use InvalidArgumentException;
use PDO;

/**
 * Bulk Action Service.
 *
 * Validates and executes mass operations directly in database with configurable record limit.
 *
 * @package App\Core\Engine\Application\Service
 */
final class BulkActionService
{
    private BulkActionSqlExecutor $sqlExecutor;

    private string $tablePrefix;

    /**
     * BulkActionService constructor.
     *
     * @param QueueRepositoryInterface|null    $queueRepository    Queue storage contract.
     * @param MetadataRepositoryInterface|null $metadataRepository Module metadata contract.
     * @param PDO|null                         $pdo                Database connection for direct execution.
     * @param string|null                      $tablePrefix        Database table prefix.
     * @param BulkActionSqlExecutor|null       $sqlExecutor        Custom SQL executor.
     */
    public function __construct(
        private ?QueueRepositoryInterface $queueRepository = null,
        private ?MetadataRepositoryInterface $metadataRepository = null,
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?BulkActionSqlExecutor $sqlExecutor = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->sqlExecutor = $sqlExecutor ?? new BulkActionSqlExecutor($this->pdo, $this->tablePrefix);
    }

    /**
     * Resolves configured default bulk edit limit from settings table.
     *
     * @return int Configured maximum record limit (defaults to 100).
     */
    public function getBulkEditLimit(): int
    {
        return $this->sqlExecutor->getBulkEditLimit();
    }

    /**
     * Executes bulk action directly and synchronously in database.
     *
     * @param string                  $moduleName Module machine name.
     * @param string                  $actionType Action identifier (bulk_edit, bulk_archive,
     *                                            bulk_restore, bulk_delete).
     * @param array<int, int|string>  $recordIds  List of record IDs to affect.
     * @param array<string, mixed>    $updates    Field values dictionary for bulk edit.
     * @param int                     $userId     Acting user identifier.
     * @return array<string, mixed> Execution summary dictionary.
     */
    public function executeBulkAction(
        string $moduleName,
        string $actionType,
        array $recordIds,
        array $updates = [],
        int $userId = 1,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): array {
        $this->assertAllowedAction($actionType);
        $cleanRecordIds = $this->sanitizeRecordIds($recordIds);

        if ($this->metadataRepository === null) {
            throw new InvalidArgumentException('Metadata repository is required for bulk action.');
        }

        if ($this->pdo === null) {
            throw new InvalidArgumentException('Database connection is required for synchronous bulk action.');
        }

        if ($context === null || !$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);

        $module = $this->metadataRepository->findModule($moduleName);
        $activeGuard = $guard ?? new PermissionGuard();
        $requiredAction = $actionType === 'bulk_delete' ? 'delete' : 'update';
        $activeGuard->assertWriteAccess($module, $context, null, [], 'user', $requiredAction);
        $safeUpdates = $actionType === 'bulk_edit'
            ? $this->filterAuthorizedBulkUpdates($module, $updates, $context, $activeGuard)
            : $updates;

        $totalRequested = count($cleanRecordIds);
        $limit = $this->getBulkEditLimit();

        $targetIds = $totalRequested > $limit
            ? array_slice($cleanRecordIds, 0, $limit)
            : $cleanRecordIds;

        $tableName = $module->tableName;
        $levelResolver = new SystemLevelResolver($this->pdo, $this->tablePrefix);
        if ($module->isPanelManaged() || $levelResolver->isLevelScopedModule($moduleName)) {
            $actorLevel = $context->actorTierId === 1
                ? ''
                : (\App\Core\Tier\Domain\Model\AppTier::tryFromTierId($context->actorTierId)?->value);
            $tableName = $levelResolver->resolveTableName($module, $actorLevel);
            $module = $module->withTableName($tableName);
        }
        $affectedCount = $this->sqlExecutor->applyActionToRecords(
            $tableName,
            $actionType,
            $targetIds,
            $safeUpdates,
            $context,
            $module,
            $activeGuard
        );

        $message = sprintf('Successfully updated %d records.', $affectedCount);
        if ($totalRequested > $limit) {
            $message = sprintf(
                'Updated %d records (operation was constrained to limit %d of %d requested).',
                $affectedCount,
                $limit,
                $totalRequested
            );
        }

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

    /**
     * Enqueues a bulk action for asynchronous background processing.
     *
     * @param string                  $moduleName Module machine name.
     * @param string                  $actionType Action identifier.
     * @param array<int, int|string>  $recordIds  List of record IDs to affect.
     * @param array<string, mixed>    $updates    Field values dictionary for bulk edit.
     * @param int                     $userId     Acting user identifier.
     * @return array<string, mixed> Enqueue summary dictionary.
     */
    public function enqueueBulkAction(
        string $moduleName,
        string $actionType,
        array $recordIds,
        array $updates = [],
        int $userId = 1,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): array {
        $this->assertAllowedAction($actionType);
        $cleanRecordIds = $this->sanitizeRecordIds($recordIds);

        if ($this->metadataRepository === null || $this->queueRepository === null) {
            throw new InvalidArgumentException('Metadata and queue repositories are required to enqueue action.');
        }
        if ($context === null || !$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);

        $module = $this->metadataRepository->findModule($moduleName);
        $activeGuard = $guard ?? new PermissionGuard();
        $requiredAction = $actionType === 'bulk_delete' ? 'delete' : 'update';
        $activeGuard->assertWriteAccess($module, $context, null, [], 'user', $requiredAction);
        $safeUpdates = $actionType === 'bulk_edit'
            ? $this->filterAuthorizedBulkUpdates($module, $updates, $context, $activeGuard)
            : $updates;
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
                $actionType,
                $totalCount,
                $jobId
            ),
        ];
    }

    private function assertAllowedAction(string $actionType): void
    {
        $allowedActions = ['bulk_edit', 'bulk_archive', 'bulk_restore', 'bulk_delete'];
        if (!in_array($actionType, $allowedActions, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported bulk action type: "%s".', $actionType));
        }
    }

    /**
     * @param array<int, mixed> $recordIds
     * @return array<int, int|string>
     */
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
     * Filters bulk edit updates strictly against declared writable fields and CBAC field write permissions.
     *
     * @param ModuleMetadata       $module  Target module metadata.
     * @param array<string, mixed> $updates Raw field updates dictionary.
     * @param PermissionContext    $context Authenticated actor permission context.
     * @param PermissionGuard      $guard   Centralized capability evaluator.
     * @return array<string, mixed> Filtered authorized updates.
     */
    private function filterAuthorizedBulkUpdates(
        ModuleMetadata $module,
        array $updates,
        PermissionContext $context,
        PermissionGuard $guard
    ): array {
        if ($updates === [] || $this->metadataRepository === null) {
            return [];
        }

        $declaredFields = [];
        foreach ($this->metadataRepository->findFields($module->id) as $field) {
            if ($field instanceof FieldMetadata && !$field->isReadonly) {
                $declaredFields[$field->fieldKey] = $field;
            }
        }

        $protected = array_flip(BulkActionSqlExecutor::PROTECTED_BULK_COLUMNS);
        $safe = [];
        foreach ($updates as $column => $value) {
            $col = (string) $column;
            if (isset($protected[$col]) || !isset($declaredFields[$col])) {
                continue;
            }
            if (!$guard->canField($context, $module->name, $col, 'write')) {
                continue;
            }
            $safe[$col] = $value;
        }

        return $safe;
    }
}
