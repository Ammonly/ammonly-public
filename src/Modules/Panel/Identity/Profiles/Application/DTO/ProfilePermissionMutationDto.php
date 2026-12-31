<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated DTO representing all profile permission mutation payloads
 * (`matrix`, `module`, `bulk-module`, `field`, `bulk-field`, `action`).
 *
 * @package App\Modules\Panel\Identity\Profiles\Application\DTO
 */
final readonly class ProfilePermissionMutationDto
{
    /**
     * @param list<array<string, mixed>> $modules
     * @param list<array<string, mixed>> $fields
     * @param list<array<string, mixed>> $actions
     */
    public function __construct(
        public array $modules = [],
        public array $fields = [],
        public array $actions = [],
        #[Data('module_name')]
        #[Length(max: 128)]
        public string $moduleName = '',
        #[Data('field_key')]
        #[Length(max: 128)]
        public string $fieldKey = '',
        #[Length(max: 32)]
        public string $permission = '',
        #[Length(max: 32)]
        public string $action = '',
        public ?bool $value = null,
        #[Data('can_view')]
        public bool $canView = false,
        #[Data('can_create')]
        public bool $canCreate = false,
        #[Data('can_edit')]
        public bool $canEdit = false,
        #[Data('can_delete')]
        public bool $canDelete = false,
        #[Data('mfa_create')]
        public ?bool $mfaCreate = null,
        #[Data('mfa_edit')]
        public ?bool $mfaEdit = null,
        #[Data('mfa_delete')]
        public ?bool $mfaDelete = null,
        #[Data('action_name')]
        #[Length(max: 128)]
        public string $actionName = '',
        #[Data('is_permitted')]
        public ?bool $isPermitted = null,
        #[Data('is_granted')]
        public ?bool $isGranted = null,
        #[Data('require_mfa')]
        public ?bool $requireMfa = null,
    ) {
    }

    public function hasModuleMfaOverride(): bool
    {
        return $this->mfaCreate !== null || $this->mfaEdit !== null || $this->mfaDelete !== null;
    }

    public function resolveEffectiveActionGrant(): bool
    {
        return (bool) ($this->isPermitted ?? $this->isGranted ?? false);
    }
}
