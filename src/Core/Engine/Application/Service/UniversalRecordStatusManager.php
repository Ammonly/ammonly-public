<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use InvalidArgumentException;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Universal Record Status Manager.
 *
 * Manages special access and lifecycle status transitions for records.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class UniversalRecordStatusManager
{
    public function __construct(
        private MetadataRepositoryInterface $metadata,
        private PermissionGuard $guard,
        private UniversalPersistenceManager $persistence,
        private EventDispatcherInterface $eventDispatcher,
        private ?RecordLifecycleHookRegistry $lifecycleHookRegistry = null,
    ) {
    }

    /**
     * Updates record status or special access with authorization and audit events.
     *
     * @throws PermissionDeniedException
     */
    public function updateRecordStatus(
        string $moduleName,
        int $id,
        int $status,
        PermissionContext $context,
        ?string $level = null
    ): void {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);
        if (!in_array($status, [0, 1, 2, 3], true)) {
            throw new InvalidArgumentException(sprintf('Invalid special_access status value: %d.', $status));
        }
        if (!$this->guard->canAction($context, 'modify_special_access', $moduleName)) {
            throw new PermissionDeniedException(
                'Only superusers are authorized to modify special access or record lifecycle.'
            );
        }

        $lookupName = SystemLevelResolver::resolveModuleLookupName($moduleName, $safeLevel, $this->metadata);
        $module   = $this->metadata->findModule($lookupName);
        $resolver = new SystemLevelResolver($this->persistence->getPdo());
        if ($module->isPanelManaged() || $resolver->isLevelScopedModule($moduleName)) {
            $module = $module->withTableName($resolver->resolveTableName($module, $safeLevel ?? ''));
        }
        $fields   = $this->metadata->findFields($module->id);
        $snapshot = $this->persistence->fetchSnapshot($module, $id, $fields);

        $isSystem = (bool) ($snapshot['is_system'] ?? false);
        if ($isSystem) {
            throw new PermissionDeniedException(
                sprintf('System records in module "%s" cannot change status.', $moduleName)
            );
        }

        $this->guard->assertTargetRecordNotSuperuser($module, $context, $snapshot);
        (new UniversalRecordSecurityPolicy($this->guard))->assertHelpdeskCompanyIsolation($module, $snapshot, $context);
        $ownerId   = (int) ($snapshot['owner'] ?? 0);
        $ownerType = (string) ($snapshot['owner_type'] ?? 'user');
        $rawCo     = $snapshot['co_owners'] ?? null;
        $coOwners  = is_array($rawCo) || is_string($rawCo) ? $rawCo : null;
        $recStatus = isset($snapshot['special_access']) ? (int) $snapshot['special_access'] : null;

        $this->guard->assertWriteAccess($module, $context, $ownerId, $coOwners, $ownerType, 'update', $recStatus);
        $this->guard->assertActionMfaStepUp($context, 'modify_special_access', $moduleName);
        $mfaOperation = $status === SpecialAccess::DELETED ? 'delete' : 'edit';
        $this->guard->assertOperationMfaStepUp($context, $moduleName, $mfaOperation, $module->name);
        $payload = ['special_access' => $status];
        if ($this->lifecycleHookRegistry !== null) {
            $this->lifecycleHookRegistry->dispatchBefore(
                new \App\Core\Engine\Domain\Event\RecordLifecycleHookContext(
                    $module, 'before_update', $id, $payload, $snapshot, $context
                )
            );
        }
        $this->persistence->updateRecordStatus($module, $id, $status, $fields);
        if ($this->lifecycleHookRegistry !== null) {
            $this->lifecycleHookRegistry->dispatchAfter(
                new \App\Core\Engine\Domain\Event\RecordLifecycleHookContext(
                    $module, 'after_update', $id, $payload, $snapshot, $context
                )
            );
        }

        $diff = ['special_access' => ['old' => $snapshot['special_access'] ?? 0, 'new' => $status]];
        $this->eventDispatcher->dispatch(new RecordUpdatedEvent($moduleName, $id, $diff, $context));
    }
}
