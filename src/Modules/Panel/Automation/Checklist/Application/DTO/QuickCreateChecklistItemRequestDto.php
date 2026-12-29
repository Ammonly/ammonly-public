<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for quick-creating a Checklist item inside the visual Designer (`?view_mode=tree`).
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\DTO
 */
final readonly class QuickCreateChecklistItemRequestDto
{
    public function __construct(
        #[Required(message: 'Target module is required.')]
        #[Regex(pattern: '/^[a-z0-9_]{1,64}$/', message: 'Target module contains invalid characters.')]
        public string $targetModule = '',
        #[Required(message: 'Stage field is required.')]
        #[Regex(pattern: '/^[a-z0-9_]{1,64}$/', message: 'Stage field contains invalid characters.')]
        public string $stageField = 'status',
        #[Required(message: 'Stage value is required.')]
        #[Length(max: 64)]
        public string $stageValue = '',
        #[Required(message: 'Checklist item name is required.')]
        #[Length(min: 1, max: 255)]
        public string $name = '',
        #[In(values: ['optional', 'soft_warning', 'hard_block'])]
        public string $enforcementMode = 'optional',
        #[Number(min: 0, max: 100)]
        public int $weight = 10,
        public ?int $parentId = null,
        public ?int $dependsOnId = null,
        #[Length(max: 2000, skipOnEmpty: true)]
        public ?string $hintText = null,
        #[Length(max: 2000, skipOnEmpty: true)]
        public ?string $stageHintText = null,
        /** @var array<string, mixed>|null */
        public ?array $visibilityConditions = null,
        /** @var array<string, mixed>|null */
        public ?array $completionConditions = null,
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $tier = null,
    ) {
    }
}
