<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Line item calculation direction: from unit net (P_9A) or unit gross (P_9B).
 */
enum CalculationBasis: string
{
    case Net = 'net';
    case Gross = 'gross';
}
