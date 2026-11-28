<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;

/**
 * Validated request DTO for resetting Gridstack widget layout preferences.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class ResetGridLayoutRequestDto
{
    public function __construct(
        #[Data('all_devices')]
        public bool $allDevices = false,
        #[Data('device_class')]
        #[Trim]
        #[In(['desktop', 'tablet', 'mobile', ''], skipOnEmpty: true)]
        public ?string $deviceClass = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toDeviceContextArray(): array
    {
        return $this->deviceClass !== null && $this->deviceClass !== ''
            ? ['device_class' => $this->deviceClass]
            : [];
    }
}
