<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Application service managing record locking and unlocking (OTRS-style ticket ownership lock).
 *
 * Enforces authentication, cross-tier boundaries, Helpdesk company isolation, `special_access = 1`,
 * `canRecord(..., 'edit')` BOLA, and atomic conditional SQL lock acquisition to prevent TOCTOU races.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class RecordLockApplicationService
{
    private const string ERR_TARGET_NOT_FOUND = 'Target record does not exist.';

    private ?PermissionGuard $permissionGuard;

    public function __construct(
        private PDO $pdo,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->permissionGuard = $permissionGuard;
    }

    /**
     * Locks a record for exclusive editing by the current actor.
     *
     * @return array{is_locked: bool, locked_by: int|null, locked_at: string|null}
     */
    public function lockRecord(
        string $moduleName,
        string $tableName,
        int $recordId,
        PermissionContext $context,
    ): array {
        $record = $this->assertActorAndFetchAuthorizedRecord($moduleName, $tableName, $recordId, $context);
        $guard = $this->requirePermissionGuard($moduleName);
        if (!$guard->canAction($context, 'lock_record', $moduleName)) {
            throw new PermissionDeniedException('You do not have permission to lock records in this module.');
        }
        $guard->assertActionMfaStepUp($context, 'lock_record', $moduleName);
        $guard->assertOperationMfaStepUp($context, $moduleName, 'edit');

        $owner = (int) ($record['owner'] ?? 0);
        $coOwners = JsonArrayHelper::toIntList($record['co_owners'] ?? []);
        $isAssigned = $owner === $context->actorUserId || in_array($context->actorUserId, $coOwners, true);
        $canForce = $guard->canAction($context, 'force_unlock_record', $moduleName);

        if (!$isAssigned && !$canForce) {
            throw new PermissionDeniedException('Only the assigned owner or co-owner can lock this record.');
        }

        $alreadyLocked = (int) ($record['is_locked'] ?? 0) === 1;
        $lockedBy = (int) ($record['locked_by'] ?? 0);
        if ($alreadyLocked && $lockedBy !== $context->actorUserId && !$canForce) {
            throw new PermissionDeniedException('Record is already locked by another user.');
        }

        $now = date('Y-m-d H:i:s');
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $sql = $canForce
            ? "UPDATE {$safeTable} SET `is_locked` = 1, `locked_by` = :locked_by, `locked_at` = :locked_at "
                . 'WHERE `id` = :id'
            : "UPDATE {$safeTable} SET `is_locked` = 1, `locked_by` = :locked_by, `locked_at` = :locked_at "
                . 'WHERE `id` = :id AND (`is_locked` = 0 OR `is_locked` IS NULL OR `locked_by` = :holder_uid)';
        $params = [':locked_by' => $context->actorUserId, ':locked_at' => $now, ':id' => $recordId];
        if (!$canForce) {
            $params[':holder_uid'] = $context->actorUserId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        if (!$canForce && $stmt->rowCount() === 0) {
            throw new PermissionDeniedException('Record is already locked by another user.');
        }

        return ['is_locked' => true, 'locked_by' => $context->actorUserId, 'locked_at' => $now];
    }

    /**
     * Unlocks a record if the actor is the lock holder or has `force_unlock_record` capability.
     *
     * @return array{is_locked: bool, locked_by: int|null, locked_at: string|null}
     */
    public function unlockRecord(
        string $moduleName,
        string $tableName,
        int $recordId,
        PermissionContext $context,
    ): array {
        $record = $this->assertActorAndFetchAuthorizedRecord($moduleName, $tableName, $recordId, $context);
        $guard = $this->requirePermissionGuard($moduleName);
        $lockedBy = (int) ($record['locked_by'] ?? 0);
        $owner = (int) ($record['owner'] ?? 0);
        $isHolder = ($lockedBy > 0 && $lockedBy === $context->actorUserId)
            || ($lockedBy === 0 && $owner === $context->actorUserId);
        $canForce = $guard->canAction($context, 'force_unlock_record', $moduleName);

        if (!$isHolder && !$canForce) {
            throw new PermissionDeniedException(
                'Only the user who locked this record or an authorized supervisor can unlock it.'
            );
        }
        $guard->assertActionMfaStepUp($context, $isHolder ? 'lock_record' : 'force_unlock_record', $moduleName);
        $guard->assertOperationMfaStepUp($context, $moduleName, 'edit');

        $safeTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare(
            "UPDATE {$safeTable} SET `is_locked` = 0, `locked_by` = NULL, `locked_at` = NULL WHERE `id` = :id"
        );
        $stmt->execute([':id' => $recordId]);

        return ['is_locked' => false, 'locked_by' => null, 'locked_at' => null];
    }

    /**
     * Toggles the lock state of a record.
     *
     * @return array{is_locked: bool, locked_by: int|null, locked_at: string|null}
     */
    public function toggleLock(
        string $moduleName,
        string $tableName,
        int $recordId,
        PermissionContext $context,
    ): array {
        $record = $this->assertActorAndFetchAuthorizedRecord($moduleName, $tableName, $recordId, $context);
        if ((int) ($record['is_locked'] ?? 0) === 1) {
            return $this->unlockRecord($moduleName, $tableName, $recordId, $context);
        }

        return $this->lockRecord($moduleName, $tableName, $recordId, $context);
    }

    /** @return array<string, mixed> */
    private function assertActorAndFetchAuthorizedRecord(
        string $moduleName,
        string $tableName,
        int $recordId,
        PermissionContext $context,
    ): array {
        if (!$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        $guard = $this->requirePermissionGuard($moduleName);
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $this->assertLockableTable($tableName, $context);

        $record = $this->fetchRecord($tableName, $recordId);
        if ($record === null) {
            throw new PermissionDeniedException(self::ERR_TARGET_NOT_FOUND);
        }
        if (array_key_exists('special_access', $record) && (int) $record['special_access'] !== 1) {
            throw new PermissionDeniedException('Cannot lock or unlock an inactive or hidden record.');
        }
        $this->assertHelpdeskCompanyScope($tableName, $moduleName, $record, $context, $guard);
        if (!$guard->canRecord($context, $record + ['module_name' => $moduleName], 'edit')) {
            throw PermissionDeniedException::ownerRequired($moduleName, (int) ($record['owner'] ?? 0));
        }

        return $record;
    }

    private function requirePermissionGuard(string $moduleName): PermissionGuard
    {
        if ($this->permissionGuard === null) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }

        return $this->permissionGuard;
    }

    private function assertLockableTable(string $tableName, PermissionContext $context): void
    {
        if (
            !SqlIdentifierValidator::isValid($tableName)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'is_locked')
        ) {
            throw new PermissionDeniedException('This module does not support record locking.');
        }
        if ($context->actorTierId !== AppTier::from('panel')->tierId()) {
            $tier = AppTier::tryFromTierId($context->actorTierId);
            if ($tier === null || !str_starts_with($tableName, $tier->prefix())) {
                throw new PermissionDeniedException('Cross-tier record lock operation is strictly forbidden.');
            }
        }
    }

    /** @param array<string, mixed> $record */
    private function assertHelpdeskCompanyScope(
        string $tableName,
        string $moduleName,
        array $record,
        PermissionContext $context,
        PermissionGuard $guard,
    ): void {
        $helpdesk = AppTier::helpdesk();
        $isHd = TierRegistry::extractTablePrefix($tableName) === $helpdesk->prefix()
            || $context->actorTierId === $helpdesk->tierId();
        if (
            !$isHd
            || !array_key_exists('company_id', $record)
            || $guard->canView($context, 'all_companies', $moduleName)
        ) {
            return;
        }
        if (
            $context->actorCompanyId === null
            || $context->actorCompanyId <= 0
            || (int) $record['company_id'] !== $context->actorCompanyId
        ) {
            throw new PermissionDeniedException('Cross-company record lock operation is forbidden.');
        }
    }

    /** @return array<string, mixed>|null */
    private function fetchRecord(string $tableName, int $recordId): ?array
    {
        return (new RecordSecurityRowReader())->fetch(
            $this->pdo,
            $tableName,
            $recordId,
            ['is_locked', 'locked_by', 'locked_at']
        );
    }
}
