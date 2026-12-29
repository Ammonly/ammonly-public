<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for Back-in-Stock email notification subscriptions.
 */
final class CmsStockAlertDto
{
    #[Required(message: 'Product ID is required.')]
    #[Number(min: 1, lessThanMinMessage: 'Invalid product ID.')]
    public int $productId = 0;

    #[Required(message: 'Email address is required.')]
    #[Email(message: 'Please provide a valid email address.')]
    public string $email = '';

    public ?int $variantId = null;

    public function __construct(
        int|string $productId = 0,
        string $email = '',
        int|string|null $variantId = null
    ) {
        $this->productId = (int) $productId;
        $this->email = strtolower(trim($email));
        $this->variantId = ($variantId !== null && (int) $variantId > 0) ? (int) $variantId : null;
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'product_id') {
            $this->productId = is_scalar($value) ? (int) $value : 0;
        } elseif ($name === 'variant_id') {
            $this->variantId = (is_scalar($value) && (int) $value > 0) ? (int) $value : null;
        }
    }

    public function __isset(string $name): bool
    {
        return $name === 'product_id' || $name === 'variant_id';
    }
}
