<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Theme\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `GET|POST /switch-theme` (`ThemeSwitchWebController`).
 */
final readonly class SwitchThemeRequestDto
{
    public function __construct(
        #[Length(max: 80, skipOnEmpty: true)]
        public ?string $theme = null,
        #[Length(max: 80, skipOnEmpty: true)]
        public ?string $uiTheme = null,
        #[Length(max: 512, skipOnEmpty: true)]
        public ?string $returnUrl = null,
    ) {
    }
}
