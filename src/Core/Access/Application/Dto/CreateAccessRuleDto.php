<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for creating an explicit access sharing or module-action rule.
 *
 * @package App\Core\Access\Application\Dto
 */
final readonly class CreateAccessRuleDto
{
    public const array ALLOWED_RULE_TYPES = ['record_sharing', 'module_action'];
    public const array ALLOWED_SCOPE_TYPES = ['subordinates', 'my_structure', 'structure', 'user', 'all'];
    public const array ALLOWED_SUBJECT_TYPES = ['user', 'structure', 'all'];

    public function __construct(
        #[Data('module_name')]
        #[Trim]
        #[Required(message: 'Field module_name is required.')]
        #[Regex(pattern: '/^[\w.-]{1,64}$/', message: 'Field module_name must be a valid module identifier.')]
        public string $moduleName = '',
        #[Data('access_id')]
        #[Integer(min: 1)]
        public int $accessId = 1,
        #[Data('rule_type')]
        #[Trim]
        #[In(self::ALLOWED_RULE_TYPES)]
        public string $ruleType = 'record_sharing',
        #[Data('scope_type')]
        #[Trim]
        #[In(self::ALLOWED_SCOPE_TYPES)]
        public string $scopeType = 'my_structure',
        #[Data('subject_type')]
        #[Trim]
        #[In(self::ALLOWED_SUBJECT_TYPES)]
        public string $subjectType = 'user',
        #[Data('subject_id')]
        #[Integer(min: 0, skipOnEmpty: new WhenNull())]
        public ?int $subjectId = null,
        #[Data('target_type')]
        #[Trim]
        #[In(self::ALLOWED_SUBJECT_TYPES, skipOnEmpty: true)]
        public ?string $targetType = null,
        #[Data('target_id')]
        #[Integer(min: 0)]
        public int $targetId = 0,
        #[Data('target_structure_id')]
        #[Integer(min: 1, skipOnEmpty: new WhenNull())]
        public ?int $targetStructureId = null,
        #[Data('target_user_id')]
        #[Integer(min: 1, skipOnEmpty: new WhenNull())]
        public ?int $targetUserId = null,
        #[Data('can_create')]
        public bool|int|string $canCreate = false,
        #[Data('can_read')]
        public bool|int|string $canRead = true,
        #[Data('can_edit')]
        public bool|int|string $canEdit = false,
        #[Data('can_delete')]
        public bool|int|string $canDelete = false,
        #[Data('is_deny')]
        public bool|int|string $isDeny = false,
        #[Trim]
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $description = null,
        #[Trim]
        #[In(UpdateModuleAccessLevelDto::ALLOWED_SCOPES, skipOnEmpty: true)]
        public ?string $scope = null,
        #[Trim]
        #[In(UpdateModuleAccessLevelDto::ALLOWED_SCOPES, skipOnEmpty: true)]
        public ?string $tier = null,
        #[Trim]
        #[In(UpdateModuleAccessLevelDto::ALLOWED_SCOPES, skipOnEmpty: true)]
        public ?string $level = null,
    ) {
    }

    public function resolveRequestedScope(): ?string
    {
        foreach ([$this->tier, $this->level, $this->scope] as $candidate) {
            if ($candidate !== null && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Converts validated DTO fields into a strict whitelisted payload array for application services.
     *
     * @return array<string, mixed>
     */
    public function toPayload(?int $overrideAccessId = null): array
    {
        $payload = [
            'access_id'           => $overrideAccessId ?? $this->accessId,
            'module_name'         => $this->moduleName,
            'rule_type'           => $this->ruleType,
            'scope_type'          => $this->scopeType,
            'subject_type'        => $this->subjectType,
            'target_id'           => $this->targetId,
            'target_structure_id' => $this->targetStructureId,
            'target_user_id'      => $this->targetUserId,
            'can_create'          => self::toBool($this->canCreate),
            'can_read'            => self::toBool($this->canRead),
            'can_edit'            => self::toBool($this->canEdit),
            'can_delete'          => self::toBool($this->canDelete),
            'is_deny'             => self::toBool($this->isDeny),
        ];
        if ($this->subjectId !== null) {
            $payload['subject_id'] = $this->subjectId;
        }
        if ($this->targetType !== null && $this->targetType !== '') {
            $payload['target_type'] = $this->targetType;
        }
        if ($this->description !== null) {
            $payload['description'] = $this->description;
        }

        return $payload;
    }

    private static function toBool(bool|int|string $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }

        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
