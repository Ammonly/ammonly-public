<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Each;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\StringValue;

/**
 * Validated request DTO for `POST /api/v1/access-definitions/{id}/module` (single or batch).
 *
 * @package App\Core\Access\Application\Dto
 */
final readonly class UpdateAccessDefinitionModuleDto
{
    /**
     * @param array<int|string, mixed> $modules
     */
    public function __construct(
        #[Data('access_level')]
        #[Trim]
        #[Required(message: 'Field access_level is required.')]
        #[In(UpdateModuleAccessLevelDto::ALLOWED_LEVELS, message: 'Field access_level must be a valid access level.')]
        public string $accessLevel = '',
        #[Data('module_name')]
        #[Trim]
        #[Regex(pattern: '/^[\w.-]{1,64}$/', skipOnEmpty: true)]
        public ?string $moduleName = null,
        #[Each([new StringValue(), new Regex('/^[\w.-]{1,64}$/')], skipOnEmpty: true)]
        public array $modules = [],
        #[Trim]
        #[Callback([UpdateModuleAccessLevelDto::class, 'validateScope'], skipOnEmpty: true)]
        public ?string $tier = null,
        #[Trim]
        #[Callback([UpdateModuleAccessLevelDto::class, 'validateScope'], skipOnEmpty: true)]
        public ?string $level = null,
        #[Trim]
        #[Callback([UpdateModuleAccessLevelDto::class, 'validateScope'], skipOnEmpty: true)]
        public ?string $scope = null,
    ) {
    }

    /**
     * @return list<string>
     */
    public function cleanModules(): array
    {
        $clean = [];
        foreach ($this->modules as $mod) {
            if (is_string($mod) && trim($mod) !== '') {
                $clean[] = trim($mod);
            }
        }

        return array_values(array_unique($clean));
    }

    public function resolveRequestedTier(): ?string
    {
        foreach ([$this->tier, $this->level, $this->scope] as $candidate) {
            if ($candidate !== null && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }
}
