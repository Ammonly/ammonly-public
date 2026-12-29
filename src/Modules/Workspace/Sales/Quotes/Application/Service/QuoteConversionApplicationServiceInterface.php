<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Sales\Quotes\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use RuntimeException;

interface QuoteConversionApplicationServiceInterface
{
    /**
     * Converts a Quote into a new Sales Order.
     *
     * @param int $quoteId
     * @param PermissionContext $context
     * @return int The ID of the newly created Order.
     * @throws RuntimeException If conversion fails.
     */
    public function convertQuoteToOrder(int $quoteId, PermissionContext $context): int;
}
