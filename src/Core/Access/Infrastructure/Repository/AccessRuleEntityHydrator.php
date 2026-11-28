<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Domain\Model\AccessRuleType;
use App\Core\Access\Domain\Model\AccessScopeType;
use App\Core\Access\Domain\Model\AccessSubjectType;

/**
 * Hydrates database associative rows into typed AccessRule domain models.
 *
 * @package App\Core\Access\Infrastructure\Repository
 */
final class AccessRuleEntityHydrator
{
    /**
     * Hydrates database associative row into typed AccessRule domain model.
     *
     * @param array<string, mixed> $row Database row.
     * @return AccessRule Hydrated model.
     */
    public static function hydrate(array $row): AccessRule
    {
        return new AccessRule(
            id:                isset($row['id']) ? (int) $row['id'] : null,
            moduleName:        (string) $row['module_name'],
            ruleType:          AccessRuleType::tryFrom((string) ($row['rule_type'] ?? ''))
                                   ?? AccessRuleType::RECORD_SHARING,
            subjectType:       AccessSubjectType::tryFrom((string) ($row['subject_type'] ?? ''))
                                   ?? AccessSubjectType::USER,
            subjectId:         (int) ($row['subject_id'] ?? 0),
            targetType:        AccessSubjectType::tryFrom((string) ($row['target_type'] ?? ''))
                                   ?? AccessSubjectType::USER,
            targetId:          (int) ($row['target_id'] ?? 0),
            canCreate:         (bool) ($row['can_create'] ?? false),
            canRead:           (bool) ($row['can_read'] ?? true),
            canEdit:           (bool) ($row['can_edit'] ?? false),
            canDelete:         (bool) ($row['can_delete'] ?? false),
            isDeny:            (bool) ($row['is_deny'] ?? false),
            description:       isset($row['description']) ? (string) $row['description'] : null,
            createdAt:         isset($row['created_at']) ? (string) $row['created_at'] : null,
            updatedAt:         isset($row['updated_at']) ? (string) $row['updated_at'] : null,
            createdBy:         isset($row['created_by']) ? (int) $row['created_by'] : null,
            accessId:          isset($row['access_id']) ? (int) $row['access_id'] : 1,
            scopeType:         AccessScopeType::tryFrom((string) ($row['scope_type'] ?? ''))
                                   ?? AccessScopeType::MY_STRUCTURE,
            targetStructureId: isset($row['target_structure_id']) ? (int) $row['target_structure_id'] : null,
            targetUserId:      isset($row['target_user_id']) ? (int) $row['target_user_id'] : null,
        );
    }
}
