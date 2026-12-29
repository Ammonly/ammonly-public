<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Wishlist\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for `POST /api/v1/cms/account/wishlist` (toggle/save product).
 *
 * @package App\Modules\Cms\Ecommerce\Wishlist\Application\DTO
 */
final readonly class CmsWishlistToggleRequestDto
{
    public function __construct(
        #[Integer(min: 1, lessThanMinMessage: 'Valid positive product_id is required.')]
        public int $productId = 0,
        #[Integer(min: 0, lessThanMinMessage: 'variant_id must be a non-negative integer.')]
        public int $variantId = 0,
    ) {
    }
}
