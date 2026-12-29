<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract for importing parsed vCard (.vcf) contact payloads into the active tier Contacts module.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Repository
 */
interface WebmailVcardContactImporterInterface
{
    /**
     * Creates or finds an existing Contact from vCard attributes.
     *
     * @param array<string, string> $vcardData
     * @return array{id: int, created: bool, name: string}
     */
    public function importContact(
        array $vcardData,
        int $actorUserId,
        ?PermissionContext $context = null
    ): array;
}
