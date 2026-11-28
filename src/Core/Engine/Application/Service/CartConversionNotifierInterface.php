<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Optional callback port notifying Shop sync subsystem when a CRM cart is converted.
 */
interface CartConversionNotifierInterface
{
    public function notifyCartConverted(
        int $crmCartId,
        string $cartStatus,
        ?int $quoteId = null,
        ?int $orderId = null,
    ): void;
}
