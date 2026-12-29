<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for enrolling a new browser extension pairing in the user profile.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\DTO
 */
final readonly class BrowserExtensionPairRequestDto
{
    public function __construct(
        #[Required(message: 'Device label is required.')]
        #[Length(
            min: 2,
            max: 100,
            lessThanMinMessage: 'Device label must be at least 2 characters.',
            greaterThanMaxMessage: 'Device label must not exceed 100 characters.'
        )]
        public string $device_label = 'Chrome Browser',
    ) {
    }
}
