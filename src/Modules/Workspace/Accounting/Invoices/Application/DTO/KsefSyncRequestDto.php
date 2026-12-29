<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for triggering KSeF v2 synchronization (`POST /api/v1/ksef/sync`)
 * from the centered KSeF Sync Modal on `#70 invoices` or `#72 cost_invoices`.
 */
final class KsefSyncRequestDto
{
    #[Data('module')]
    #[In(['invoices', 'cost_invoices'])]
    public string $module = 'invoices';

    #[Data('invoice_id')]
    #[Integer(min: 1, skipOnEmpty: true)]
    public ?int $invoiceId = null;

    #[Data('structure_id')]
    #[Integer(min: 1, skipOnEmpty: true)]
    public ?int $structureId = null;

    #[Data('include_subject3')]
    public bool $includeSubject3 = false;
}
