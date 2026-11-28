<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Newsletter\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Domain repository contract for resolving CRM Contacts, Companies, and Partners by subscriber email.
 */
interface CrmNewsletterPartnerLookupRepositoryInterface
{
    /**
     * Resolves matching active Contact and linked Company or Partner by normalized email address.
     *
     * @return array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }|null
     */
    public function findContactAndOrganizationByEmail(
        string $normalizedEmail,
        ?PermissionContext $context = null,
        ?object $permissionGuard = null
    ): ?array;
}
