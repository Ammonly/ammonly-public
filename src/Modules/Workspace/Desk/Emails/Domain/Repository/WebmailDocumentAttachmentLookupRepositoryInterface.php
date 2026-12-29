<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Domain repository contract for loading BOLA-authorized document binary attachments for Webmail compose.
 */
interface WebmailDocumentAttachmentLookupRepositoryInterface
{
    /**
     * @return array{filename: string, mime_type: string, content: string, document_name: string}|null
     */
    public function findAuthorizedDocumentBinary(int $documentId, ?PermissionContext $context): ?array;
}
