<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RecordStatus;
use App\Shared\Utils\JsonArrayHelper;

/**
 * Validates record edit permissions and system/business-state record immutability.
 *
 * @package App\Core\Engine\Presentation\Web\Support
 */
final readonly class RecordEditPermissionGuard
{
    public function __construct(
        private ?PermissionGuard $permissionGuard = null,
        private ?object $connectionHandle = null,
        private string $tablePrefix = '',
        private ?BusinessRecordStateLockGuard $stateLockGuard = null,
    ) {
    }

    /**
     * @param array<string, mixed>      $record
     * @param array<string, mixed>      $proposedChanges
     * @param array<int, FieldMetadata> $fields
     */
    public function canEditRecord(
        string $moduleName,
        array $record,
        PermissionContext $context,
        ?ModuleMetadata $module = null,
        array $proposedChanges = [],
        array $fields = [],
    ): bool {
        if ($this->permissionGuard === null) {
            return false;
        }

        try {
            $this->assertCanEditRecord($moduleName, $record, $context, $module, $proposedChanges, $fields);

            return true;
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    /**
     * Checks whether the record is locked by fiscal/declarative state rules against full-record editing.
     *
     * @param array<string, mixed>      $record
     * @param array<int, FieldMetadata> $fields
     */
    public function isRecordStateLocked(
        string $moduleName,
        array $record,
        array $fields = [],
        ?PermissionContext $context = null,
    ): bool {
        $lockGuard = $this->stateLockGuard
            ?? BusinessRecordStateLockGuard::fromHandle($this->connectionHandle, $this->tablePrefix);
        $reason = $lockGuard->detectMutationBlockReason(
            $moduleName,
            $record,
            'edit',
            [],
            $fields,
            $context,
            $this->permissionGuard
        );

        return $reason !== null && $reason !== 'RECORD_EXPLICITLY_LOCKED';
    }

    /**
     * Validates that the record is not system-locked and user has edit rights.
     *
     * @param string                    $moduleName      Module machine name.
     * @param array<string, mixed>      $record          Record attributes.
     * @param PermissionContext         $context         User permission context.
     * @param ModuleMetadata|null       $module          Optional resolved module metadata for owner-scope awareness.
     * @param array<string, mixed>      $proposedChanges Optional field map (e.g. single quick-edit field).
     * @param array<int, FieldMetadata> $fields          Optional module field definitions for lock exemptions.
     * @throws PermissionDeniedException If modification is forbidden or permission guard is unavailable.
     */
    public function assertCanEditRecord(
        string $moduleName,
        array $record,
        PermissionContext $context,
        ?ModuleMetadata $module = null,
        array $proposedChanges = [],
        array $fields = [],
    ): void {
        if ((bool) ($record['is_system'] ?? false)) {
            throw new PermissionDeniedException(
                sprintf('System records in module "%s" are read-only and cannot be modified.', $moduleName)
            );
        }

        $guard = $this->permissionGuard;
        if ($guard === null) {
            throw new PermissionDeniedException(
                sprintf('Permission guard unavailable; edit access denied for module "%s".', $moduleName)
            );
        }
        $guard->assertTargetRecordNotSuperuser($moduleName, $context, $record);
        $recStatus = $this->resolveRecordLifecycleStatus($record);
        if ($recStatus === RecordStatus::HIDDEN && !$guard->canView($context, 'hidden_record', $moduleName)) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        $this->assertNotLockedByAnotherUser($moduleName, $record, $context, $guard);
        $lockGuard = $this->stateLockGuard
            ?? BusinessRecordStateLockGuard::fromHandle($this->connectionHandle, $this->tablePrefix);
        $lockReason = $lockGuard->detectMutationBlockReason(
            $moduleName,
            $record,
            'edit',
            $proposedChanges,
            $fields,
            $context,
            $guard
        );
        if ($lockReason !== null && $lockReason !== 'RECORD_EXPLICITLY_LOCKED') {
            throw new PermissionDeniedException(
                sprintf('Record in module "%s" is locked (%s) and cannot be modified.', $moduleName, $lockReason)
            );
        }
        $requiresOwnerRecordCheck = ($module === null || $module->hasOwnerScope())
            && RecordCapabilityEvaluator::hasOwnerScopeFields($record);
        if (ModuleMetadata::matchesBootstrapCapability($moduleName, 'filter_definition')) {
            $this->assertSystemFilterEditable($record, $context, $guard);
        } elseif (
            $guard->getProfileRepository() !== null
            && (!$guard->canAction($context, 'edit', $moduleName)
                || ($requiresOwnerRecordCheck
                    && !$guard->canRecord($context, $record + ['module_name' => $moduleName], 'edit')))
        ) {
            throw new PermissionDeniedException(
                sprintf('Edit access denied for module "%s".', $moduleName)
            );
        }
    }

    /** @param array<string, mixed> $record */
    private function resolveRecordLifecycleStatus(array $record): ?int
    {
        if (array_key_exists('special_access', $record)) {
            return (int) $record['special_access'];
        }

        return array_key_exists('record_status', $record) ? (int) $record['record_status'] : null;
    }

    /** @param array<string, mixed> $record */
    private function assertNotLockedByAnotherUser(
        string $moduleName,
        array $record,
        PermissionContext $context,
        PermissionGuard $guard
    ): void {
        if ((int) ($record['is_locked'] ?? 0) !== 1) {
            return;
        }
        $lockedBy = isset($record['locked_by']) ? (int) $record['locked_by'] : 0;
        $owner = isset($record['owner']) ? (int) $record['owner'] : 0;
        $isLockHolder = ($lockedBy > 0 && $lockedBy === $context->actorUserId)
            || ($lockedBy === 0 && $owner === $context->actorUserId);
        if (!$isLockHolder && !$guard->canAction($context, 'force_unlock_record', $moduleName)) {
            throw new PermissionDeniedException(
                'This record is locked by the assigned engineer and cannot be modified.'
            );
        }
    }

    /** @param array<string, mixed> $record */
    private function assertSystemFilterEditable(
        array $record,
        PermissionContext $context,
        PermissionGuard $guard
    ): void {
        if ($guard->canAction($context, 'manage_system_filters', 'engine')) {
            return;
        }
        $owner = isset($record['owner']) ? (int) $record['owner'] : 0;
        $coOwners = JsonArrayHelper::toIntList($record['co_owners'] ?? []);
        $canEdit = ($owner > 0 && $owner === $context->actorUserId)
            || in_array($context->actorUserId, $coOwners, true);
        if (!$canEdit) {
            throw new PermissionDeniedException('Only the filter owner or co-owner can modify this filter.');
        }
    }
}
