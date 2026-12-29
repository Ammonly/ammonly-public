<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\BulkActionSqlExecutor;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueBulkMutationRepositoryInterface;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlQueueBulkMutationRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/** Executes background batch updates in safe chunks with heartbeats and progress reporting. */
final class BulkActionJobHandler implements JobHandlerInterface
{
    public const string JOB_TYPE = 'bulk_action';

    /** Clears in-memory columns cache (primarily for tests). */
    public static function clearColumnsCache(): void
    {
        SqlTableSchemaHelper::resetMemoryState();
    }

    private readonly string $tablePrefix;
    private readonly QueueBulkMutationRepositoryInterface $bulkRepository;
    private readonly BusinessRecordStateLockGuard $lockGuard;
    private readonly ?PermissionGuard $permissionGuard;

    public function __construct(
        PDO|QueueBulkMutationRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        ?PermissionGuard $permissionGuard = null,
        ?BusinessRecordStateLockGuard $lockGuard = null,
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->bulkRepository = $pdo instanceof QueueBulkMutationRepositoryInterface
            ? $pdo
            : new SqlQueueBulkMutationRepository($pdo, $this->tablePrefix);
        $this->lockGuard = $lockGuard ?? BusinessRecordStateLockGuard::fromHandle($pdo, $this->tablePrefix);
        $this->permissionGuard = $permissionGuard;
    }

    /** {@inheritdoc} */
    public function supports(): string
    {
        return self::JOB_TYPE;
    }

    /** {@inheritdoc} */
    public function handle(QueueJob $job, QueueRepositoryInterface $queueRepository): string
    {
        $payload = $job->payload;
        $moduleName = (string) ($payload['module_name'] ?? '');
        $actionType = (string) ($payload['action'] ?? 'bulk_edit');
        $recordIds = (array) ($payload['record_ids'] ?? []);

        if ($moduleName === '' || $recordIds === []) {
            return 'No records or invalid module provided for bulk processing.';
        }
        $ctx = $this->resolveAuthorizedContext($job, $payload, $moduleName, $actionType);
        $resolvedTable = $ctx !== null ? $this->bulkRepository->resolveModuleTableName($moduleName) : null;
        $tableName = ($resolvedTable !== null && $this->tableExists($resolvedTable)) ? $resolvedTable : null;
        if ($ctx === null || $tableName === null) {
            return $ctx === null
                ? 'Access denied for bulk action.'
                : sprintf('Module table for "%s" could not be resolved.', $moduleName);
        }

        return $this->executeBatchChunks($job, $queueRepository, $tableName, $ctx);
    }

    private function executeBatchChunks(
        QueueJob $job,
        QueueRepositoryInterface $queueRepository,
        string $tableName,
        PermissionContext $ctx,
    ): string {
        $payload = $job->payload;
        $moduleName = (string) ($payload['module_name'] ?? '');
        $actionType = (string) ($payload['action'] ?? 'bulk_edit');
        $recordIds = (array) ($payload['record_ids'] ?? []);
        $updates = (array) ($payload['updates'] ?? []);
        $totalRecords = count($recordIds);
        $processedRecords = 0;
        $queueRepository->updateProgress($job->id, 0, $totalRecords, new DateTimeImmutable());
        foreach (array_chunk($recordIds, 100) as $chunk) {
            $processedRecords += $this->processChunk($tableName, $chunk, $actionType, $updates, $ctx, $moduleName);
            $queueRepository->updateProgress($job->id, $processedRecords, $totalRecords, new DateTimeImmutable());
        }

        return sprintf(
            'Successfully executed mass action "%s" on %d/%d records in module "%s".',
            $actionType,
            $processedRecords,
            $totalRecords,
            $moduleName
        );
    }

    /** @param array<string, mixed> $payload */
    private function resolveAuthorizedContext(
        QueueJob $job,
        array $payload,
        string $moduleName,
        string $actionType,
    ): ?PermissionContext {
        if ($this->permissionGuard === null) {
            return null;
        }
        $hasExplicitActor = array_key_exists('actor_user_id', $payload) || array_key_exists('user_id', $payload);
        $actorId = (int) ($payload['actor_user_id'] ?? $payload['user_id'] ?? $job->createdBy);
        $ctx = $payload['permission_context'] ?? null;
        if ($hasExplicitActor && $actorId <= 0) {
            $ctx = null;
        } elseif (!$ctx instanceof PermissionContext) {
            $ctx = $actorId > 0 ? $this->resolveActorPermissionContext($actorId) : null;
        }
        $requiredAction = $actionType === 'bulk_delete' ? 'delete' : 'edit';

        return ($ctx instanceof PermissionContext
            && $this->permissionGuard->canView($ctx, $moduleName)
            && $this->permissionGuard->canAction($ctx, $requiredAction, $moduleName)) ? $ctx : null;
    }

    private function resolveActorPermissionContext(int $actorId): PermissionContext
    {
        $scope = $this->bulkRepository->findActiveActorScope($actorId);
        $tierId = AppTier::tryFromPrefix($this->tablePrefix)?->tierId() ?? 1;

        return new PermissionContext(
            $actorId,
            '127.0.0.1',
            false,
            true,
            actorProfileId: $scope['profile_id'] ?? null,
            actorTierId: $tierId,
            actorCompanyId: $scope['company_id'] ?? null
        );
    }

    private function tableExists(string $tableName): bool
    {
        return $this->bulkRepository->hasTable($tableName);
    }

    private function hasColumn(string $tableName, string $columnName): bool
    {
        return $this->bulkRepository->hasColumn($tableName, $columnName);
    }

    /**
     * @param array<int, int|string> $chunk
     * @param array<string, mixed>   $updates
     */
    private function processChunk(
        string $tableName,
        array $chunk,
        string $actionType,
        array $updates,
        ?PermissionContext $ctx = null,
        string $moduleName = '',
    ): int {
        $columnValues = $this->resolveActionColumnValues($tableName, $actionType, $updates, $ctx, $moduleName);
        if ($chunk === [] || $columnValues === []) {
            return 0;
        }
        $authorizedIds = $ctx !== null
            ? $this->filterAuthorizedIds($tableName, $moduleName, $chunk, $ctx, $actionType, $updates)
            : array_values($chunk);
        if ($authorizedIds === []) {
            return 0;
        }

        return $columnValues === null
            ? $this->bulkRepository->hardDeleteNonSystemRecords($tableName, $authorizedIds)
            : $this->bulkRepository->applyBulkColumnUpdate($tableName, $authorizedIds, $columnValues);
    }

    /**
     * @param array<int, int|string> $chunk
     * @param array<string, mixed>   $updates
     * @return list<int|string>
     */
    private function filterAuthorizedIds(
        string $tableName,
        string $moduleName,
        array $chunk,
        PermissionContext $ctx,
        string $actionType,
        array $updates = [],
    ): array {
        $rows = $this->bulkRepository->fetchRecordSnapshotsForAuthorization($tableName, $chunk);
        $op = $actionType === 'bulk_delete' ? 'delete' : 'write';
        $lockOp = match ($actionType) {
            'bulk_delete' => 'delete',
            'bulk_archive', 'bulk_restore' => 'edit_state',
            default => 'edit',
        };
        $authorized = [];
        foreach ($rows as $id => $row) {
            $canRec = $this->permissionGuard?->canRecord($ctx, $row + ['module_name' => $moduleName], $op) === true;
            $lockReason = $this->lockGuard->detectMutationBlockReason(
                $moduleName,
                $row,
                $lockOp,
                $updates,
                [],
                $ctx,
                $this->permissionGuard
            );
            if ($canRec && $lockReason === null) {
                $authorized[] = $id;
            }
        }

        return $authorized;
    }

    /**
     * @param array<string, mixed> $updates
     * @return array<string, mixed>|null
     */
    private function resolveActionColumnValues(
        string $tableName,
        string $actionType,
        array $updates,
        ?PermissionContext $ctx,
        string $moduleName,
    ): ?array {
        $accessCol = $this->resolveAccessColumn($tableName);

        return match ($actionType) {
            'bulk_archive' => $this->resolveStatusMutation($tableName, $accessCol, SpecialAccess::ARCHIVED),
            'bulk_restore' => $this->resolveStatusMutation($tableName, $accessCol, SpecialAccess::AVAILABLE),
            'bulk_delete'  => $accessCol === null ? null : [$accessCol => SpecialAccess::DELETED],
            'bulk_edit'    => $this->resolveEditColumnValues($tableName, $updates, $ctx, $moduleName),
            default        => throw new InvalidArgumentException(
                sprintf('Unsupported bulk action type "%s"', $actionType)
            ),
        };
    }

    private function resolveAccessColumn(string $tableName): ?string
    {
        if ($this->hasColumn($tableName, 'special_access')) {
            return 'special_access';
        }

        return $this->hasColumn($tableName, 'record_status') ? 'record_status' : null;
    }

    /** @return array<string, int> */
    private function resolveStatusMutation(string $tableName, ?string $accessCol, int $targetStatus): array
    {
        if ($accessCol === null) {
            throw new InvalidArgumentException(sprintf(
                'Table "%s" does not support record statuses (missing special_access column).',
                $tableName
            ));
        }

        return [$accessCol => $targetStatus];
    }

    /**
     * @param array<string, mixed> $updates
     * @return array<string, mixed>
     */
    private function resolveEditColumnValues(
        string $tableName,
        array $updates,
        ?PermissionContext $ctx,
        string $moduleName,
    ): array {
        $filtered = [];
        foreach ($updates as $column => $value) {
            $colName = (string) $column;
            if (in_array(strtolower($colName), BulkActionSqlExecutor::PROTECTED_BULK_COLUMNS, true)) {
                continue;
            }
            if (
                $ctx !== null
                && $this->permissionGuard !== null
                && !$this->permissionGuard->canField($ctx, $moduleName, $colName, 'write')
            ) {
                continue;
            }
            if (SqlIdentifierValidator::isValid($colName) && $this->hasColumn($tableName, $colName)) {
                $filtered[$colName] = $value;
            }
        }

        return $filtered;
    }
}
