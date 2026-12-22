<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Action;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Audit\Application\Service\ActionAuditHashChainService;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\RecordLockApplicationService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;

/**
 * Concrete DomainActionHandler executing lifecycle actions (`archive`, `restore`, `bulk_archive`,
 * `bulk_restore`, `bulk_delete`, `lock_record`, `force_unlock_record`) with `BusinessRecordStateLockGuard`
 * enforcement, proper concurrency lock routing, and redacted hash-chained audit logging.
 *
 * @package App\Core\Engine\Application\Action
 */
final readonly class EngineRecordLifecycleActionHandler extends AbstractDomainActionHandler
{
    private const array SUPPORTED_ACTIONS = [
        'archive',
        'restore',
        'bulk_archive',
        'bulk_restore',
        'bulk_delete',
        'lock_record',
        'force_unlock_record',
    ];

    public function __construct(
        private UniversalCrudServiceInterface $crudService,
        ?PermissionGuard $permissionGuard = null,
        BusinessRecordStateLockGuard $stateLockGuard = new BusinessRecordStateLockGuard(),
        ?ActionAuditHashChainService $auditChain = null,
        private ?RecordLockApplicationService $lockService = null,
        private ?MetadataRepositoryInterface $metadata = null,
    ) {
        parent::__construct($permissionGuard, $stateLockGuard, $auditChain);
    }

    public function supports(string $moduleName, string $actionName, string $targetType = 'single'): bool
    {
        unset($moduleName, $targetType);

        return in_array($actionName, self::SUPPORTED_ACTIONS, true);
    }

    /**
     * @param list<int>            $recordIds
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function doExecute(
        string $moduleName,
        string $actionName,
        array $recordIds,
        array $payload,
        PermissionContext $context,
    ): array {
        unset($payload);
        $processed = 0;

        foreach ($recordIds as $id) {
            if ($actionName === 'lock_record' || $actionName === 'force_unlock_record') {
                $this->executeLockAction($moduleName, $actionName, $id, $context);
            } else {
                $this->assertNotStateLocked($moduleName, $id, $context);
                $this->executeStatusAction($moduleName, $actionName, $id, $context);
            }
            $processed++;
        }

        return [
            'module'    => $moduleName,
            'action'    => $actionName,
            'processed' => $processed,
        ];
    }

    private function assertNotStateLocked(string $moduleName, int $recordId, PermissionContext $context): void
    {
        $snapshot = $this->crudService->read($moduleName, $recordId, $context);
        $blockReason = $this->stateLockGuard->detectMutationBlockReason(
            $moduleName,
            $snapshot,
            'edit_state',
            [],
            [],
            $context,
            $this->permissionGuard
        );
        if ($blockReason !== null) {
            throw new PermissionDeniedException(sprintf(
                'Record #%d in module "%s" cannot change lifecycle state (%s).',
                $recordId,
                $moduleName,
                $blockReason
            ));
        }
    }

    private function executeStatusAction(
        string $moduleName,
        string $actionName,
        int $id,
        PermissionContext $context
    ): void {
        match ($actionName) {
            'archive', 'bulk_archive' => $this->crudService->updateRecordStatus($moduleName, $id, 2, $context),
            'restore', 'bulk_restore' => $this->crudService->updateRecordStatus($moduleName, $id, 1, $context),
            'bulk_delete'             => $this->crudService->updateRecordStatus($moduleName, $id, 3, $context),
            default                   => null,
        };
    }

    private function executeLockAction(
        string $moduleName,
        string $actionName,
        int $id,
        PermissionContext $context
    ): void {
        if ($this->lockService !== null && $this->metadata !== null) {
            $module = $this->metadata->findModule($moduleName);
            if ($actionName === 'lock_record') {
                $this->lockService->lockRecord($moduleName, $module->tableName, $id, $context);
            } else {
                $this->lockService->unlockRecord($moduleName, $module->tableName, $id, $context);
            }

            return;
        }

        if ($actionName === 'lock_record') {
            $this->crudService->update(
                $moduleName,
                $id,
                ['is_locked' => 1, 'locked_by' => $context->actorUserId],
                $context
            );

            return;
        }

        $this->crudService->update(
            $moduleName,
            $id,
            ['is_locked' => 0, 'locked_by' => null],
            $context
        );
    }
}
