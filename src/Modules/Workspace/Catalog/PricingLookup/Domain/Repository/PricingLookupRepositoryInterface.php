<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Catalog\PricingLookup\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Domain repository contract for user pricing lookup operations (taxes and discounts).
 *
 * @package App\Modules\Workspace\Catalog\PricingLookup\Domain\Repository
 */
interface PricingLookupRepositoryInterface
{
    /**
     * Retrieves all active tax definitions visible to the active actor context.
     *
     * @return list<array<string, mixed>> List of active tax records.
     */
    public function getActiveTaxes(?PermissionContext $context = null): array;

    /**
     * Retrieves all active discount definitions visible to the active actor context.
     *
     * @return list<array<string, mixed>> List of active discount records.
     */
    public function getActiveDiscounts(?PermissionContext $context = null): array;
}
