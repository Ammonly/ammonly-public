<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Sales\Quotes\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure Domain contract checking idempotent Quote -> Order conversion locks.
 */
interface QuoteOrderConversionGuardRepositoryInterface
{
    /**
     * Checks whether a non-deleted order row already references `$quoteId` (locking `FOR UPDATE` inside transactions).
     */
    public function hasExistingConvertedOrder(string $orderTable, int $quoteId): bool;
}
