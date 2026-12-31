<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Count;

/**
 * Validated request body DTO for `POST /api/v1/cost-invoices/{id}/allocate-orders`.
 *
 * Accepts an empty `allocations` array to clear all order cost allocations on the cost invoice.
 */
final readonly class AllocateCostInvoiceOrdersDto
{
    /**
     * @param array<int|string, mixed> $allocations
     */
    public function __construct(
        #[Data('allocations')]
        #[Count(min: 0, max: 100)]
        public array $allocations = [],
    ) {
    }
}
