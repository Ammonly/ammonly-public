<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for enrolling a new DAV synchronization device.
 */
final readonly class DavCreateDeviceDto
{
    public function __construct(
        #[Length(max: 128, greaterThanMaxMessage: 'Device name must not exceed 128 characters.')]
        public string $device_name = '',
        #[In(['ios', 'android', 'macos', 'other'], message: 'Invalid device type.')]
        public string $device_type = 'ios',
    ) {
    }
}
