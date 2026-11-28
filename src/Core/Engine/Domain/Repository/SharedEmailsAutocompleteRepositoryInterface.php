<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Lookup contract for searching person email suggestions across Contacts and Users in the active tier.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface SharedEmailsAutocompleteRepositoryInterface
{
    /**
     * Searches active tier contacts and users matching the query string under actor visibility rules.
     *
     * @param string                 $query           Non-empty search phrase (name or email substring).
     * @param int                    $limit           Maximum number of items (`1..25`).
     * @param PermissionContext|null $context         Optional authenticated actor security context.
     * @param bool                   $includeContacts Whether actor is authorized to query contacts.
     * @param bool                   $includeUsers    Whether actor is authorized to query users.
     * @return list<array{first_name: string, last_name: string, email: string, source: string}>
     */
    public function searchByQuery(
        string $query,
        int $limit = 10,
        ?PermissionContext $context = null,
        bool $includeContacts = true,
        bool $includeUsers = true
    ): array;
}
