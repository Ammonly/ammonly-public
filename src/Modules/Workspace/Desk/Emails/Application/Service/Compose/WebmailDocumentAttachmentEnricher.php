<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Compose;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailDocumentAttachmentLookupRepositoryInterface;
use Exception;

/**
 * Stages an authorized `documents` file as a preloaded attachment chip when composing an email
 * from the 360° Timeline (`attach_document_id` query parameter).
 */
final readonly class WebmailDocumentAttachmentEnricher
{
    public function __construct(
        private WebmailAttachmentStagingService $stagingService,
        private ?WebmailDocumentAttachmentLookupRepositoryInterface $documentLookupRepo = null,
    ) {
    }

    /**
     * @return array{attachment: array<string, string>|null, document_name: string}
     */
    public function stageDocumentIfAuthorized(
        int $documentId,
        ?PermissionContext $permContext,
    ): array {
        $doc = ($documentId > 0 && $this->documentLookupRepo !== null && $permContext !== null)
            ? $this->documentLookupRepo->findAuthorizedDocumentBinary($documentId, $permContext)
            : null;
        if ($doc === null || $doc['content'] === '') {
            return ['attachment' => null, 'document_name' => ''];
        }

        $result = ['attachment' => null, 'document_name' => ''];
        try {
            $staged = $this->stagingService->stageFile(
                bin2hex(random_bytes(16)),
                $doc['filename'],
                $doc['mime_type'],
                $doc['content'],
                ($permContext !== null && $permContext->actorUserId > 0) ? $permContext->actorUserId : null
            );
            $result = ['attachment' => $staged, 'document_name' => $doc['document_name']];
        } catch (Exception $e) {
            error_log('[WebmailDocumentAttachmentEnricher] Staging failed: ' . $e->getMessage());
        }

        return $result;
    }
}
