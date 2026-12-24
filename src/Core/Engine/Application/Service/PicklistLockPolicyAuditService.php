<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\DeclarativeRecordLockPolicyLoader;
use App\Core\Api\Application\Security\DeclarativeRecordStateLockEvaluator;
use App\Core\Engine\Application\Dto\AbstractPicklistValueDto;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\PicklistValueRepositoryInterface;
use Exception;

/**
 * Enforces explicit consequence confirmation when mutating status lock policy fields (`locks_record_edit`,
 * `is_lock_irreversible`, `unlock_action`, `required_transition_action`, `lock_exempt_fields_json`), guards
 * fiscal lock options against non-operational field exemptions, and writes full policy diffs to the audit trail.
 *
 * @phpstan-type NormalizedLockPolicy array{
 *     locks: int,
 *     irrev: int,
 *     unlock: string|null,
 *     transition: string|null,
 *     exempt: list<string>
 * }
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

    public function validateCreateConfirmation(
        AbstractPicklistValueDto $dto,
        string $picklistName = '',
        string $valueCode = '',
        int $picklistId = 0,
    ): ?string {
        $resolvedName = $picklistName !== '' ? $picklistName : $this->resolvePicklistName($picklistId);
        $policy = self::extractDtoPolicy($dto);
        $fiscalErr = self::validateFiscalExemptions(
            $policy['exempt'],
            DeclarativeRecordLockPolicyLoader::isBootstrapFiscalLockOption($resolvedName, $valueCode)
        );
        if ($fiscalErr !== null) {
            return $fiscalErr;
        }
        $hasLockConfig = $policy['locks'] === 1
            || $policy['irrev'] === 1
            || $policy['unlock'] !== null
            || $policy['transition'] !== null
            || $policy['exempt'] !== [];

        return ($hasLockConfig && $dto->confirmLockPolicyChange !== 1) ? self::ERR_CONFIRMATION_REQUIRED : null;
    }

    public function recordCreateAuditIfLocked(
        int $picklistId,
        string $valueCode,
        AbstractPicklistValueDto $dto,
        PermissionContext $context,
    ): void {
        DeclarativeRecordStateLockEvaluator::resetMemoryState();
        $policy = self::extractDtoPolicy($dto);
        $isEmpty = $policy['locks'] === 0
            && $policy['irrev'] === 0
            && $policy['transition'] === null
            && $policy['exempt'] === [];
        if ($isEmpty) {
            return;
        }

        $newSummary = self::formatPolicySummary($valueCode, $dto->label, $policy);
        $this->writeAuditDiff($picklistId, '(none)', $newSummary, $context);
    }

    /**
     * @return array{0: ?string, 1: ?array<string, mixed>}
     */
    public function validateUpdateConfirmation(
        int $picklistId,
        int $valueId,
        AbstractPicklistValueDto $dto,
        string $picklistName = '',
    ): array {
        $newPolicy = self::extractDtoPolicy($dto);
        $hasLockRequest = $dto->hasLockPolicyInput || $newPolicy['locks'] === 1 || $dto->confirmLockPolicyChange === 1;
        $previous = ($this->hasRealPersistenceDriver || $hasLockRequest)
            ? $this->valueRepository->findValue($valueId, $picklistId)
            : null;

        $optionCode = $dto->value !== '' ? $dto->value : (string) ($previous['value'] ?? '');
        $resolvedName = $picklistName !== '' ? $picklistName : $this->resolvePicklistName($picklistId);
        $isFiscal = self::isFiscalOption($resolvedName, $optionCode, $previous);
        $fiscalErr = self::validateFiscalExemptions($newPolicy['exempt'], $isFiscal);
        if ($fiscalErr !== null) {
            return [$fiscalErr, $previous];
        }

        if ($previous === null) {
            $needsConfirm = $hasLockRequest && $newPolicy['locks'] === 1 && $dto->confirmLockPolicyChange !== 1;

            return [$needsConfirm ? self::ERR_CONFIRMATION_REQUIRED : null, null];
        }

        $oldPolicy = self::extractRowPolicy($previous);
        $changed = $oldPolicy !== $newPolicy;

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

        $oldPolicy = self::extractRowPolicy($previous);
        $newPolicy = self::extractDtoPolicy($dto);
        if ($oldPolicy === $newPolicy) {
            return;
        }

        $code = $resolvedValueCode !== '' ? $resolvedValueCode : (string) ($previous['value'] ?? '');
        $oldLabel = (string) ($previous['label'] ?? $dto->label);
        $newLabel = $dto->label !== '' ? $dto->label : $oldLabel;

        $this->writeAuditDiff(
            $picklistId,
            self::formatPolicySummary($code, $oldLabel, $oldPolicy),
            self::formatPolicySummary($code, $newLabel, $newPolicy),
            $context
        );
    }

    /**
     * @param list<string> $exemptFields
     */
    private static function validateFiscalExemptions(array $exemptFields, bool $isFiscal): ?string
    {
        if (!$isFiscal || $exemptFields === []) {
            return null;
        }
        $allowed = array_flip(DeclarativeRecordStateLockEvaluator::FISCAL_OPERATIONAL_EXEMPT_FIELDS);
        $forbidden = [];
        foreach ($exemptFields as $field) {
            if (!isset($allowed[$field])) {
                $forbidden[] = $field;
            }
        }
        if ($forbidden === []) {
            return null;
        }

        return sprintf(
            'Non-operational fiscal field(s) cannot be exempted from a fiscal status lock: %s.',
            implode(', ', $forbidden)
        );
    }

    /**
     * @param array<string, mixed>|null $previous
     */
    private static function isFiscalOption(string $picklistName, string $optionCode, ?array $previous): bool
    {
        if (DeclarativeRecordLockPolicyLoader::isBootstrapFiscalLockOption($picklistName, $optionCode)) {
            return true;
        }
        $rawMeta = $previous['meta_json'] ?? null;
        if (!is_string($rawMeta) || trim($rawMeta) === '') {
            return false;
        }
        $decoded = json_decode($rawMeta, true);

        return is_array($decoded) && !empty($decoded['fiscal_lock']);
    }

    /** @return NormalizedLockPolicy */
    private static function extractDtoPolicy(AbstractPicklistValueDto $dto): array
    {
        $irrev = $dto->isLockIrreversible === 1 ? 1 : 0;
        $locks = ($dto->locksRecordEdit === 1 || $irrev === 1) ? 1 : 0;

        return [
            'locks' => $locks,
            'irrev' => $irrev,
            'unlock' => self::normalizeAction($dto->unlockAction),
            'transition' => self::normalizeAction($dto->requiredTransitionAction),
            'exempt' => self::normalizeExemptList($dto->lockExemptFields),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return NormalizedLockPolicy
     */
    private static function extractRowPolicy(array $row): array
    {
        $irrev = !empty($row['is_lock_irreversible']) ? 1 : 0;
        $locks = (!empty($row['locks_record_edit']) || $irrev === 1) ? 1 : 0;

        return [
            'locks' => $locks,
            'irrev' => $irrev,
            'unlock' => self::normalizeAction($row['unlock_action'] ?? null),
            'transition' => self::normalizeAction($row['required_transition_action'] ?? null),
            'exempt' => self::normalizeExemptList($row['lock_exempt_fields_json'] ?? null),
        ];
    }

    /** @return list<string> */
    private static function normalizeExemptList(mixed $raw): array
    {
        $parsed = AbstractPicklistValueDto::parseLockExemptFields($raw) ?? [];
        sort($parsed);

        return $parsed;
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

    /** @param NormalizedLockPolicy $policy */
    private static function formatPolicySummary(string $code, string $label, array $policy): string
    {
        $header = trim($label) !== '' ? sprintf('%s (%s)', $code, trim($label)) : $code;
        $parts = [
            'locks_record_edit=' . $policy['locks'],
            'is_lock_irreversible=' . $policy['irrev'],
        ];
        if ($policy['locks'] === 1 && $policy['irrev'] === 0) {
            $parts[] = 'unlock_action=' . ($policy['unlock'] ?? 'force_unlock_record');
        } elseif ($policy['unlock'] !== null) {
            $parts[] = 'unlock_action=' . $policy['unlock'];
        }
        if ($policy['transition'] !== null) {
            $parts[] = 'required_transition_action=' . $policy['transition'];
        }
        if ($policy['exempt'] !== []) {
            $parts[] = 'lock_exempt_fields=[' . implode(',', $policy['exempt']) . ']';
        }

        return $header . ': ' . implode(', ', $parts);
    }

    private function resolvePicklistName(int $picklistId): string
    {
        return ($picklistId > 0 && $this->hasRealPersistenceDriver)
            ? $this->valueRepository->findPicklistName($picklistId)
            : '';
    }

    private static function normalizeAction(mixed $val): ?string
    {
        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }
}
