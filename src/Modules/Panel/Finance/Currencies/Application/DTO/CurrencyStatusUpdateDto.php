<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;

/**
 * Validated request DTO for toggling currency active state (`PATCH /api/v1/currencies/{code}/status`)
 * and Panel web form actions (`/settings/currencies/*`).
 */
final readonly class CurrencyStatusUpdateDto
{
    public function __construct(
        #[Data('is_active')]
        public bool $isActive = true,
        public string $code = '',
        public int $id = 0,
        public string $tier = ''
    ) {
    }
}
