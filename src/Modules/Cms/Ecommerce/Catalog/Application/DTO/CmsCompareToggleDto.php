<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for toggling or clearing storefront product comparison entries.
 */
final readonly class CmsCompareToggleDto
{
    public function __construct(
        #[Number(min: 0)]
        public int $productId = 0,
        public bool|int|string $clear = false,
    ) {
    }
}
