<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for transitioning an invoice across the 5-stage approval workflow.
 */
final class InvoiceStatusTransitionDto
{
    #[Data('target_status')]
    #[Required]
    #[In(['draft', 'verification', 'pending_approval', 'accepted', 'cancelled'])]
    public string $targetStatus = '';
}
