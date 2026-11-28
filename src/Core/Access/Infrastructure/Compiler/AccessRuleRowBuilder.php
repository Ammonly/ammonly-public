<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Domain\Model\AccessRuleType;
use App\Core\Access\Domain\Model\AccessScopeType;
use App\Core\Access\Domain\Model\AccessSubjectType;
use Generator;

/**
 * Evaluates and merges materialized user-owner access rows per user with O(1) user-scoped memory.
 */
final readonly class AccessRuleRowBuilder
{
    public function __construct(
        private AccessScopeResolver $scopeResolver
    ) {
    }

    /**
     * Streams deduplicated owner rows one user at a time so multi-thousand-user runs use O(owners_per_user) RAM.
     *
     * @param list<int>        $userIds
     * @param list<AccessRule> $rules
     * @return Generator<int, array{
     *     user_id: int,
     *     module_name: string,
     *     owner_type: string,
     *     owner_id: int,
     *     can_read: int,
     *     can_edit: int,
     *     can_delete: int,
     *     is_deny: int
     * }>
     */
    public function streamRowsForModule(string $moduleName, array $userIds, array $rules): Generator
    {
        $sortedRules = $this->sortSharingRules($rules);

        foreach ($userIds as $uId) {
            /**
             * @var array<string, array{
             *     user_id: int,
             *     module_name: string,
             *     owner_type: string,
             *     owner_id: int,
             *     can_read: int,
             *     can_edit: int,
             *     can_delete: int,
             *     is_deny: int
             * }> $userMerged
             */
            $userMerged = [];
            $sIds = $this->scopeResolver->getUserStructureIds($uId);
            $sIdMap = array_fill_keys($sIds, true);
            $userAccessId = $this->scopeResolver->getUserAccessId($uId);
            $this->appendDirectOwnership($userMerged, $uId, $moduleName, $sIds);

            foreach ($sortedRules as $rule) {
                $this->appendSharingRule($userMerged, $rule, $uId, $userAccessId, $moduleName, $sIds, $sIdMap);
            }

            foreach ($userMerged as $row) {
                yield $row;
            }
            unset($userMerged, $sIds, $sIdMap);
        }
    }

    /**
     * Materializes deduplicated owner rows as an array for unit-level callers.
     *
     * @param list<int>        $userIds
     * @param list<AccessRule> $rules
     * @return list<array{
     *     user_id: int,
     *     module_name: string,
     *     owner_type: string,
     *     owner_id: int,
     *     can_read: int,
     *     can_edit: int,
     *     can_delete: int,
     *     is_deny: int
     * }>
     */
    public function buildRowsForModule(string $moduleName, array $userIds, array $rules): array
    {
        return iterator_to_array($this->streamRowsForModule($moduleName, $userIds, $rules), false);
    }

    /**
     * @param list<AccessRule> $rules
     * @return list<AccessRule>
     */
    private function sortSharingRules(array $rules): array
    {
        $sharing = array_values(array_filter(
            $rules,
            static fn(AccessRule $r): bool => $r->ruleType === AccessRuleType::RECORD_SHARING
        ));
        usort(
            $sharing,
            static fn(AccessRule $a, AccessRule $b): int => ((int) $a->isDeny) <=> ((int) $b->isDeny)
        );

        return $sharing;
    }

    /**
     * @param array<string, array<string, int|string>> $merged
     * @param list<int> $sIds
     */
    private function appendDirectOwnership(array &$merged, int $uId, string $moduleName, array $sIds): void
    {
        $flags = ['read' => 1, 'edit' => 1, 'delete' => 1, 'deny' => 0];
        $this->mergeRow($merged, $uId, $moduleName, AccessSubjectType::USER->value, $uId, $flags);
        foreach ($sIds as $sId) {
            $this->mergeRow($merged, $uId, $moduleName, AccessSubjectType::STRUCTURE->value, $sId, $flags);
        }
    }

    /**
     * @param array<string, array<string, int|string>> $merged
     * @param list<int>        $sIds
     * @param array<int, true> $sIdMap
     */
    private function appendSharingRule(
        array &$merged,
        AccessRule $rule,
        int $uId,
        int $userAccessId,
        string $moduleName,
        array $sIds,
        array $sIdMap
    ): void {
        $isSubjectMatch = match ($rule->subjectType) {
            AccessSubjectType::ALL => true,
            AccessSubjectType::USER => $rule->subjectId === 0 || $rule->subjectId === $uId,
            AccessSubjectType::STRUCTURE => $rule->subjectId === 0 || isset($sIdMap[$rule->subjectId]),
        };

        if (!$isSubjectMatch || ($rule->accessId > 0 && $userAccessId > 0 && $rule->accessId !== $userAccessId)) {
            return;
        }

        $this->expandRuleTargets($merged, $rule, $uId, $moduleName, $sIds);
    }

    /**
     * @param array<string, array<string, int|string>> $merged
     * @param list<int> $sIds
     */
    private function expandRuleTargets(
        array &$merged,
        AccessRule $rule,
        int $uId,
        string $moduleName,
        array $sIds
    ): void {
        if ($rule->targetId > 0 || $rule->targetType === AccessSubjectType::ALL) {
            match ($rule->targetType) {
                AccessSubjectType::USER => $this->appendUserScope($merged, $rule, $uId, $moduleName),
                AccessSubjectType::STRUCTURE => $this->appendStructureScope($merged, $rule, $uId, $moduleName),
                AccessSubjectType::ALL => $this->appendRuleRow($merged, $uId, $moduleName, 'all', 0, $rule),
            };
            return;
        }

        match ($rule->scopeType) {
            AccessScopeType::SUBORDINATES => $this->appendSubordinatesScope($merged, $rule, $uId, $moduleName),
            AccessScopeType::MY_STRUCTURE => $this->appendMyStructureScope($merged, $rule, $uId, $moduleName, $sIds),
            AccessScopeType::STRUCTURE => $this->appendStructureScope($merged, $rule, $uId, $moduleName),
            AccessScopeType::USER => $this->appendUserScope($merged, $rule, $uId, $moduleName),
            AccessScopeType::ALL => $this->appendRuleRow($merged, $uId, $moduleName, 'all', 0, $rule),
        };
    }

    /** @param array<string, array<string, int|string>> $merged */
    private function appendSubordinatesScope(array &$merged, AccessRule $rule, int $uId, string $moduleName): void
    {
        foreach ($this->scopeResolver->getSubordinateUserIds($uId) as $subId) {
            $this->appendRuleRow($merged, $uId, $moduleName, 'user', $subId, $rule);
        }
    }

    /**
     * @param array<string, array<string, int|string>> $merged
     * @param list<int> $sIds
     */
    private function appendMyStructureScope(
        array &$merged,
        AccessRule $rule,
        int $uId,
        string $moduleName,
        array $sIds
    ): void {
        foreach ($sIds as $sId) {
            $this->appendRuleRow($merged, $uId, $moduleName, 'structure', $sId, $rule);
            foreach ($this->scopeResolver->getStructureMemberIds($sId) as $mId) {
                $this->appendRuleRow($merged, $uId, $moduleName, 'user', $mId, $rule);
            }
        }
    }

    /** @param array<string, array<string, int|string>> $merged */
    private function appendStructureScope(array &$merged, AccessRule $rule, int $uId, string $moduleName): void
    {
        $targetStructureId = $rule->targetStructureId ?? $rule->targetId;
        if ($targetStructureId > 0) {
            $this->appendRuleRow($merged, $uId, $moduleName, 'structure', $targetStructureId, $rule);
            foreach ($this->scopeResolver->getStructureMemberIds($targetStructureId) as $mId) {
                $this->appendRuleRow($merged, $uId, $moduleName, 'user', $mId, $rule);
            }
        }
    }

    /** @param array<string, array<string, int|string>> $merged */
    private function appendUserScope(array &$merged, AccessRule $rule, int $uId, string $moduleName): void
    {
        $targetUserId = $rule->targetUserId ?? $rule->targetId;
        if ($targetUserId > 0) {
            $this->appendRuleRow($merged, $uId, $moduleName, 'user', $targetUserId, $rule);
        }
    }

    /** @param array<string, array<string, int|string>> $merged */
    private function appendRuleRow(
        array &$merged,
        int $uId,
        string $moduleName,
        string $ownerType,
        int $ownerId,
        AccessRule $rule
    ): void {
        $isDeny = (int) $rule->isDeny;
        $this->mergeRow($merged, $uId, $moduleName, $ownerType, $ownerId, [
            'read'   => $isDeny === 1 ? 0 : (int) $rule->canRead,
            'edit'   => $isDeny === 1 ? 0 : (int) $rule->canEdit,
            'delete' => $isDeny === 1 ? 0 : (int) $rule->canDelete,
            'deny'   => $isDeny,
        ]);
    }

    /**
     * @param array<string, array<string, int|string>>          $merged
     * @param array{read: int, edit: int, delete: int, deny: int} $flags
     */
    private function mergeRow(
        array &$merged,
        int $uId,
        string $moduleName,
        string $ownerType,
        int $ownerId,
        array $flags
    ): void {
        $key = $ownerType . '|' . $ownerId;
        if (!isset($merged[$key])) {
            $merged[$key] = [
                'user_id'     => $uId,
                'module_name' => $moduleName,
                'owner_type'  => $ownerType,
                'owner_id'    => $ownerId,
                'can_read'    => $flags['read'],
                'can_edit'    => $flags['edit'],
                'can_delete'  => $flags['delete'],
                'is_deny'     => $flags['deny'],
            ];
            return;
        }

        if ($flags['deny'] === 1 || (int) $merged[$key]['is_deny'] === 1) {
            $merged[$key]['can_read'] = 0;
            $merged[$key]['can_edit'] = 0;
            $merged[$key]['can_delete'] = 0;
            $merged[$key]['is_deny'] = 1;
            return;
        }

        $merged[$key]['can_read'] = max((int) $merged[$key]['can_read'], $flags['read']);
        $merged[$key]['can_edit'] = max((int) $merged[$key]['can_edit'], $flags['edit']);
        $merged[$key]['can_delete'] = max((int) $merged[$key]['can_delete'], $flags['delete']);
    }
}
