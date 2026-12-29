<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for clearing a tier log file.
 *
 * @package App\Modules\Panel\Server\Debugging\Application\DTO
 */
final readonly class ClearDebugLogRequestDto
{
    public function __construct(
        #[Length(min: 1, max: 128)]
        #[Regex('/^[A-Za-z0-9._-]+$/')]
        public string $file = 'php_errors.log',
    ) {
    }
}
