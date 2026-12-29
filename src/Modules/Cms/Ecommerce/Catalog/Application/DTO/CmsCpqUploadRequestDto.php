<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for `POST /shop/cpq/upload` form metadata.
 *
 * @package App\Modules\Cms\Ecommerce\Catalog\Application\DTO
 */
final readonly class CmsCpqUploadRequestDto
{
    public function __construct(
        #[Data('product_id')]
        #[Integer(min: 1, max: 2147483647)]
        public int $productId = 0,
    ) {
    }
}
