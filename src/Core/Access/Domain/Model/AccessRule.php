<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Access Rule Domain Entity.
 *
 * Represents an explicit access grant or denial configured by the administrator.
 *
 * @package App\Core\Access\Domain\Model
 */
final readonly class AccessRule
{
    /**
     * AccessRule constructor.
     *
     * @param int|null          $id          Primary key or null for new rules.
     * @param string            $moduleName  Target module name.
     * @param AccessRuleType    $ruleType    Classification (module action or record sharing).
     * @param AccessSubjectType $subjectType Subject actor type (user or structure).
     * @param int               $subjectId   Subject actor identifier.
     * @param AccessSubjectType $targetType  Target owner type (user, structure, all).
     * @param int               $targetId    Target owner identifier.
     * @param bool              $canCreate   Whether creation permission is affected.
     * @param bool              $canRead     Whether read permission is affected.
     * @param bool              $canEdit     Whether update permission is affected.
     * @param bool              $canDelete   Whether delete permission is affected.
     * @param bool              $isDeny      True for DENY rule, false for GRANT rule.
     * @param string|null       $description Optional administrative note.
     * @param string|null       $createdAt   Creation ISO timestamp.
     * @param string|null       $updatedAt   Last update ISO timestamp.
     * @param int|null          $createdBy   Actor user ID who defined the rule.
     */
    public function __construct(
        public ?int $id,
        public string $moduleName,
        public AccessRuleType $ruleType = AccessRuleType::RECORD_SHARING,
        public AccessSubjectType $subjectType = AccessSubjectType::USER,
        public int $subjectId = 0,
        public AccessSubjectType $targetType = AccessSubjectType::USER,
        public int $targetId = 0,
        public bool $canCreate = false,
        public bool $canRead = true,
        public bool $canEdit = false,
        public bool $canDelete = false,
        public bool $isDeny = false,
        public ?string $description = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        public ?int $createdBy = null,
        public int $accessId = 1,
        public AccessScopeType $scopeType = AccessScopeType::MY_STRUCTURE,
        public ?int $targetStructureId = null,
        public ?int $targetUserId = null,
    ) {
    }

    /**
     * Converts domain rule to serializable associative array.
     *
     * @return array<string, mixed> Serialized data.
     */
    public function toArray(): array
    {
        return [
            'id'                  => $this->id,
            'access_id'           => $this->accessId,
            'module_name'         => $this->moduleName,
            'rule_type'           => $this->ruleType->value,
            'rule_type_label'     => $this->ruleType->label(),
            'scope_type'          => $this->scopeType->value,
            'scope_type_label'    => $this->scopeType->label(),
            'subject_type'        => $this->subjectType->value,
            'subject_type_label'  => $this->subjectType->label(),
            'subject_id'          => $this->subjectId,
            'target_type'         => $this->targetType->value,
            'target_type_label'   => $this->targetType->label(),
            'target_id'           => $this->targetId,
            'target_structure_id' => $this->targetStructureId,
            'target_user_id'      => $this->targetUserId,
            'can_create'          => $this->canCreate,
            'can_read'            => $this->canRead,
            'can_edit'            => $this->canEdit,
            'can_delete'          => $this->canDelete,
            'is_deny'             => $this->isDeny,
            'description'         => $this->description,
            'created_at'          => $this->createdAt,
            'updated_at'          => $this->updatedAt,
            'created_by'          => $this->createdBy,
        ];
    }
}
