<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `POST /api/v1/engine/widgets/positions`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class SaveGridPositionsRequestDto
{
    /**
     * @param list<mixed>|null $items
     */
    public function __construct(
        public ?array $items = null,
        #[Data('device_class')]
        #[Trim]
        #[In(['desktop', 'tablet', 'mobile', ''], skipOnEmpty: true)]
        public ?string $deviceClass = null,
        #[Trim]
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $tier = null,
        #[Trim]
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $level = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toDeviceContextArray(): array
    {
        return array_filter([
            'device_class' => $this->deviceClass !== '' ? $this->deviceClass : null,
            'tier'         => $this->tier !== '' ? $this->tier : null,
            'level'        => $this->level !== '' ? $this->level : null,
        ], static fn(mixed $v): bool => $v !== null);
    }
}
