<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for toggling a Dashboard widget's visibility.
 *
 * @package App\Modules\Dashboard\Application\DTO
 */
final readonly class ToggleWidgetRequestDto
{
    public function __construct(
        #[Required(message: 'Missing widget identifier.')]
        #[Regex(pattern: '/^[a-z0-9_.-]{1,64}$/i', message: 'Invalid widget identifier.')]
        public string $widget = '',
        public bool|int|string $enable = false,
    ) {
    }

    public function shouldEnable(): bool
    {
        if (is_bool($this->enable)) {
            return $this->enable;
        }
        if (is_int($this->enable)) {
            return $this->enable === 1;
        }

        return filter_var(trim($this->enable), FILTER_VALIDATE_BOOLEAN);
    }
}
