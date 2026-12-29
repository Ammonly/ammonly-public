<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Domain Repository Contract for resolving email recipient addresses across business modules.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Repository
 */
interface WebmailRecipientLookupRepositoryInterface
{
    /**
     * Resolves valid email addresses for given module and record IDs.
     *
     * @param string                 $module    Module name (e.g. 'contacts', 'companies', 'leads').
     * @param list<int>              $recordIds List of primary keys.
     * @param PermissionContext|null $context   Per-request permission context.
     * @return list<string> List of validated, unique email addresses.
     */
    public function resolveBulkModuleEmails(
        string $module,
        array $recordIds,
        ?PermissionContext $context = null
    ): array;
}
