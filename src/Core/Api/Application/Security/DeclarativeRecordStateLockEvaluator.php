<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use PDO;

/**
 * Evaluates declarative picklist-value record locks, irreversibility, status transition/unlock
 * CBAC capabilities, and dual Field + Picklist-Value field exemptions across all modules.
 *
 * @phpstan-import-type OptionLockPolicy from DeclarativeRecordLockPolicyLoader
 * @phpstan-import-type ModuleLockMeta from DeclarativeRecordLockPolicyLoader
 */
final readonly class DeclarativeRecordStateLockEvaluator implements ResettableCacheInterface
{
    private const array IGNORED_DIFF_KEYS = ['updated_at', 'updated_by', '_level', 'level', '_csrf', '_token'];

    private DeclarativeRecordLockPolicyLoader $policyLoader;

    public function __construct(
        ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?DeclarativeRecordLockPolicyLoader $policyLoader = null,
    ) {
        $this->policyLoader = $policyLoader ?? new DeclarativeRecordLockPolicyLoader($pdo, $tablePrefix);
    }

    public static function resetMemoryState(): void
    {
        DeclarativeRecordLockPolicyLoader::resetMemoryState();
    }

    /**
     * Evaluates declarative picklist state locks, exemptions, and transition capabilities.
     *
     * @param array<string, mixed>      $recordSnapshot
     * @param array<string, mixed>      $proposedChanges
     * @param array<int, FieldMetadata> $fields
     */
    public function evaluate(
        string $moduleName,
        array $recordSnapshot,
        string $operation = 'edit',
        array $proposedChanges = [],
        array $fields = [],
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): ?string {
        $cleanMod = strtolower(trim($moduleName));
        $meta = $this->policyLoader->resolveModuleLockMeta($cleanMod, $recordSnapshot, $proposedChanges, $fields);
        $transitionBlock = $this->detectTransitionPermissionBlock(
            $cleanMod,
            $recordSnapshot,
            $proposedChanges,
            $meta,
            $context,
            $guard
        );
        if ($transitionBlock !== null || $operation === 'create' || $recordSnapshot === []) {
            return $transitionBlock;
        }

        return $this->detectActiveStateLockBlock(
            $cleanMod,
            $recordSnapshot,
            $operation,
            $proposedChanges,
            $meta,
            $context,
            $guard
        );
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $changes
     * @param ModuleLockMeta       $meta
     */
    private function detectTransitionPermissionBlock(
        string $moduleName,
        array $snapshot,
        array $changes,
        array $meta,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): ?string {
        foreach ($meta['picklist_fields'] as $fieldKey => $pkSpec) {
            if (!array_key_exists($fieldKey, $changes)) {
                continue;
            }
            $newVal = strtolower(trim((string) ($changes[$fieldKey] ?? '')));
            $oldVal = strtolower(trim((string) ($snapshot[$fieldKey] ?? '')));
            if ($newVal === '' || ($snapshot !== [] && $newVal === $oldVal)) {
                continue;
            }
            $policy = $this->policyLoader->findOptionPolicy($pkSpec['picklist_id'], $pkSpec['picklist_name'], $newVal);
            $reqAction = $policy['required_transition_action'] ?? null;
            if ($reqAction !== null && $reqAction !== '') {
                $allowed = $guard !== null && $context !== null && $guard->canAction($context, $reqAction, $moduleName);
                if (!$allowed) {
                    return 'STATUS_TRANSITION_PERMISSION_DENIED:' . $reqAction;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $changes
     * @param ModuleLockMeta       $meta
     */
    private function detectActiveStateLockBlock(
        string $moduleName,
        array $snapshot,
        string $operation,
        array $changes,
        array $meta,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): ?string {
        [$lockReason, $lockedField, $activePolicy] = $this->resolveCurrentLockState($snapshot, $meta);
        if ($lockReason === null || $operation !== 'edit' || $changes === []) {
            return $lockReason;
        }

        $changedKeys = $this->extractChangedFieldKeys($snapshot, $changes);
        if ($changedKeys === []) {
            return null;
        }

        $exitBlock = ($lockedField !== null && in_array($lockedField, $changedKeys, true))
            ? $this->detectLockedStatusExitBlock($moduleName, $snapshot, $activePolicy, $context, $guard)
            : null;
        $remainingKeys = array_values(array_filter(
            $changedKeys,
            static fn(string $k): bool => $k !== $lockedField
        ));

        return $exitBlock
            ?? ($this->areAllChangedFieldsExempt($remainingKeys, $meta, $activePolicy) ? null : $lockReason);
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param ModuleLockMeta       $meta
     * @return array{0: string|null, 1: string|null, 2: OptionLockPolicy|null}
     */
    private function resolveCurrentLockState(array $snapshot, array $meta): array
    {
        $isFiscalLocked = $this->hasExternalFiscalLock($snapshot);
        foreach ($meta['picklist_fields'] as $fieldKey => $pkSpec) {
            $curVal = strtolower(trim((string) ($snapshot[$fieldKey] ?? '')));
            if ($curVal === '') {
                continue;
            }
            $policy = $this->policyLoader->findOptionPolicy($pkSpec['picklist_id'], $pkSpec['picklist_name'], $curVal);
            if ($policy !== null && $policy['locks_record_edit']) {
                $reason = ($policy['fiscal_lock'] || $isFiscalLocked)
                    ? 'RECORD_FISCALLY_FINALIZED'
                    : 'RECORD_LOCKED_BY_STATUS';
                return [$reason, $fieldKey, $policy];
            }
        }

        return $isFiscalLocked ? ['RECORD_FISCALLY_FINALIZED', null, null] : [null, null, null];
    }

    /** @param array<string, mixed> $row */
    private function hasExternalFiscalLock(array $row): bool
    {
        if (!empty($row['is_immutable'])) {
            return true;
        }
        $ksefRef = trim((string) ($row['ksef_number'] ?? $row['ksef_reference_number'] ?? ''));
        $ksefStatus = strtolower(trim((string) (
            $row['ksef_status'] ?? $row['ksef_sync_status'] ?? $row['fiscal_status'] ?? ''
        )));

        return $ksefRef !== ''
            || in_array($ksefStatus, ['accepted', 'submitted', 'fiscalized', 'processing', 'offline_pending'], true);
    }

    /**
     * @param array<string, mixed>  $snapshot
     * @param OptionLockPolicy|null $policy
     */
    private function detectLockedStatusExitBlock(
        string $moduleName,
        array $snapshot,
        ?array $policy,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): ?string {
        $inExternalCirculation = $this->hasExternalFiscalLock($snapshot) && !empty($snapshot['ksef_number']);
        if (($policy['is_lock_irreversible'] ?? false) || $inExternalCirculation) {
            return 'RECORD_LOCK_IRREVERSIBLE';
        }
        $unlockAction = $policy['unlock_action'] ?? null;
        if ($unlockAction !== null && $unlockAction !== '') {
            $allowed = $guard !== null && $context !== null && $guard->canAction($context, $unlockAction, $moduleName);
            if (!$allowed) {
                return 'STATUS_UNLOCK_PERMISSION_DENIED:' . $unlockAction;
            }
        }

        return null;
    }

    /**
     * @param list<string>          $changedKeys
     * @param ModuleLockMeta        $meta
     * @param OptionLockPolicy|null $activePolicy
     */
    private function areAllChangedFieldsExempt(array $changedKeys, array $meta, ?array $activePolicy): bool
    {
        $valueExempt = array_flip($activePolicy['lock_exempt_fields'] ?? []);
        foreach ($changedKeys as $key) {
            $isFieldExempt = $meta['editable_when_locked'][$key] ?? false;
            if (!$isFieldExempt && !isset($valueExempt[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $changes
     * @return list<string>
     */
    private function extractChangedFieldKeys(array $snapshot, array $changes): array
    {
        $ignored = array_flip(self::IGNORED_DIFF_KEYS);
        $changed = [];
        foreach ($changes as $key => $newVal) {
            $col = (string) $key;
            if (
                !isset($ignored[$col])
                && self::normalizeScalar($snapshot[$col] ?? null) !== self::normalizeScalar($newVal)
            ) {
                $changed[] = $col;
            }
        }

        return $changed;
    }

    private static function normalizeScalar(mixed $val): string
    {
        if ($val === null || is_scalar($val)) {
            return trim((string) $val);
        }

        return json_encode($val) ?: '';
    }
}
