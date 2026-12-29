<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\InvoicePayments\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Count;

/**
 * Validated request DTO for allocating a CRM Payment (#74) across M:M linked accounting documents.
 */
final class AllocateInvoicePaymentDto
{
    /** @var list<array<string, mixed>> */
    #[Data('allocations')]
    #[Count(min: 1, max: 100)]
    public array $allocations = [];
}
