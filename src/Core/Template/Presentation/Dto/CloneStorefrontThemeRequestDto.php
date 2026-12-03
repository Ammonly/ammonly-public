<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\Type\BooleanType;

/**
 * Validated DTO for cloning a Storefront theme into a child-override package
 * (`POST /api/v1/system/view-templates/clone`).
 *
 * @package App\Core\Template\Presentation\Dto
 */
final readonly class CloneStorefrontThemeRequestDto
{
    /**
     * @param list<string> $seedOverrides
     */
    public function __construct(
        #[Trim]
        #[Required]
        #[Regex(pattern: '/^(?:template_)?[a-z0-9][a-z0-9_-]{1,47}$/i')]
        public string $slug = '',
        #[Trim]
        #[Required]
        #[Length(min: 2, max: 120)]
        public string $name = '',
        #[Data('source_template_id')]
        #[Number(min: 1, skipOnEmpty: true)]
        public ?int $sourceTemplateId = null,
        #[Data('set_as_default')]
        #[BooleanType(skipOnEmpty: true)]
        public bool $setAsDefault = false,
        #[Data('seed_overrides')]
        public array $seedOverrides = [],
        #[Data('custom_css')]
        #[Length(max: 32768, skipOnEmpty: true)]
        public string $customCss = '',
    ) {
    }
}
