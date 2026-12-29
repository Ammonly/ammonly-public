<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Thrown when a customer order is not found or inaccessible under Anti-IDOR security checks.
 *
 * @package App\Modules\Cms\Ecommerce\Checkout\Domain\Exception
 */
final class OrderNotFoundException extends RuntimeException
{
    public static function forOrder(int $orderId): self
    {
        return new self("Order with ID {$orderId} was not found or access is denied.");
    }
}
