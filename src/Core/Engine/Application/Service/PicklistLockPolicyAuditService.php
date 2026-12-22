<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\DeclarativeRecordStateLockEvaluator;
use App\Core\Engine\Application\Dto\AbstractPicklistValueDto;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\PicklistValueRepositoryInterface;
use Exception;

/**
 * Enforces explicit consequence confirmation when adding or removing status lock flags (`locks_record_edit`,
 * `is_lock_irreversible`) on `#19 system_picklists` values and records changes on the parent picklist's audit trail.
 */
final readonly class PicklistLockPolicyAuditService
{
    public const string AUDIT_FIELD_KEY = 'picklist_value_lock_policy';
    public const string ERR_CONFIRMATION_REQUIRED =
        'Confirmation of record lock policy consequences is required before enabling or removing a status lock.';

    public function __construct(
        private PicklistValueRepositoryInterface $valueRepository,
        private ?AuditRepositoryInterface $auditRepository = null,
        private bool $hasRealPersistenceDriver = false,
    ) {
    }

    public function validateCreateConfirmation(AbstractPicklistValueDto $dto): ?string
    {
        $enablesLock = $dto->locksRecordEdit === 1 || $dto->isLockIrreversible === 1;
        if ($enablesLock && $dto->confirmLockPolicyChange !== 1) {
            return self::ERR_CONFIRMATION_REQUIRED;
        }

        return null;
    }

    public function recordCreateAuditIfLocked(
        int $picklistId,
        string $valueCode,
        AbstractPicklistValueDto $dto,
        PermissionContext $context,
    ): void {
        DeclarativeRecordStateLockEvaluator::resetMemoryState();
        $locks = ($dto->locksRecordEdit === 1 || $dto->isLockIrreversible === 1) ? 1 : 0;
        $irrev = $dto->isLockIrreversible === 1 ? 1 : 0;
        if ($locks === 0 && $irrev === 0) {
            return;
        }

        $newSummary = self::formatPolicySummary($valueCode, $dto->label, $locks, $irrev, $dto->unlockAction);
        $this->writeAuditDiff($picklistId, '(none)', $newSummary, $context);
    }

    /**
     * @return array{0: ?string, 1: ?array<string, mixed>}
     */
    public function validateUpdateConfirmation(
        int $picklistId,
        int $valueId,
        AbstractPicklistValueDto $dto,
    ): array {
        [$newLocks, $newIrrev] = self::extractDtoLockPair($dto);
        $hasLockRequest = $dto->hasLockPolicyInput || $newLocks === 1 || $dto->confirmLockPolicyChange === 1;
        $previous = ($this->hasRealPersistenceDriver || $hasLockRequest)
            ? $this->valueRepository->findValue($valueId, $picklistId)
            : null;

        if ($previous === null) {
            $needsConfirm = $hasLockRequest && $newLocks === 1 && $dto->confirmLockPolicyChange !== 1;

            return [$needsConfirm ? self::ERR_CONFIRMATION_REQUIRED : null, null];
        }

        [$oldLocks, $oldIrrev] = self::extractRowLockPair($previous);
        $changed = ($oldLocks !== $newLocks) || ($oldIrrev !== $newIrrev);

        return [($changed && $dto->confirmLockPolicyChange !== 1) ? self::ERR_CONFIRMATION_REQUIRED : null, $previous];
    }

    /**
     * @param array<string, mixed>|null $previous
     */
    public function recordUpdateAuditIfChanged(
        int $picklistId,
        ?array $previous,
        string $resolvedValueCode,
        AbstractPicklistValueDto $dto,
        PermissionContext $context,
    ): void {
        DeclarativeRecordStateLockEvaluator::resetMemoryState();
        if ($previous === null) {
            return;
        }

        [$oldLocks, $oldIrrev] = self::extractRowLockPair($previous);
        $oldUnlock = self::normalizeAction($previous['unlock_action'] ?? null);
        [$newLocks, $newIrrev] = self::extractDtoLockPair($dto);
        $newUnlock = self::normalizeAction($dto->unlockAction);

        if ($oldLocks === $newLocks && $oldIrrev === $newIrrev && $oldUnlock === $newUnlock) {
            return;
        }

        $code = $resolvedValueCode !== '' ? $resolvedValueCode : (string) ($previous['value'] ?? '');
        $oldLabel = (string) ($previous['label'] ?? $dto->label);
        $newLabel = $dto->label !== '' ? $dto->label : $oldLabel;

        $this->writeAuditDiff(
            $picklistId,
            self::formatPolicySummary($code, $oldLabel, $oldLocks, $oldIrrev, $oldUnlock),
            self::formatPolicySummary($code, $newLabel, $newLocks, $newIrrev, $newUnlock),
            $context
        );
    }

    /** @return array{0: int, 1: int} */
    private static function extractDtoLockPair(AbstractPicklistValueDto $dto): array
    {
        $irrev = $dto->isLockIrreversible === 1 ? 1 : 0;
        $locks = ($dto->locksRecordEdit === 1 || $irrev === 1) ? 1 : 0;

        return [$locks, $irrev];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: int, 1: int}
     */
    private static function extractRowLockPair(array $row): array
    {
        $irrev = !empty($row['is_lock_irreversible']) ? 1 : 0;
        $locks = (!empty($row['locks_record_edit']) || $irrev === 1) ? 1 : 0;

        return [$locks, $irrev];
    }

    private function writeAuditDiff(
        int $picklistId,
        string $oldSummary,
        string $newSummary,
        PermissionContext $context,
    ): void {
        if ($this->auditRepository === null || $picklistId <= 0 || $oldSummary === $newSummary) {
            return;
        }
        try {
            $this->auditRepository->logUpdate(
                'system_picklists',
                $picklistId,
                [self::AUDIT_FIELD_KEY => ['old' => $oldSummary, 'new' => $newSummary]],
                $context
            );
        } catch (Exception $e) {
            error_log('[PicklistLockPolicyAuditService] Audit write skipped: ' . $e->getMessage());
        }
    }

    private static function formatPolicySummary(
        string $code,
        string $label,
        int $locksEdit,
        int $irreversible,
        ?string $unlockAction,
    ): string {
        $header = trim($label) !== '' ? sprintf('%s (%s)', $code, trim($label)) : $code;
        $parts = [
            'locks_record_edit=' . $locksEdit,
            'is_lock_irreversible=' . $irreversible,
        ];
        if ($locksEdit === 1 && $irreversible === 0) {
            $parts[] = 'unlock_action=' . ($unlockAction ?? 'force_unlock_record');
        }

        return $header . ': ' . implode(', ', $parts);
    }

    private static function normalizeAction(mixed $val): ?string
    {
        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }
}
