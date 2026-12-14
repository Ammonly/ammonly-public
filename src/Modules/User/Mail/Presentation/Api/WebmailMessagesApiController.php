<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Modules\Mail\Application\Service\WebmailAuthServiceInterface;
use App\Modules\Mail\Domain\Contract\WebmailMessageServiceInterface;
use App\Modules\Mail\Domain\Contract\WebmailSenderServiceInterface;
use App\Modules\Mail\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Mail\Domain\Model\MailSearchCriteriaDto;
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\User\CurrentUser;

/**
 * REST API Sub-Controller for Webmail Message operations: listing, details, attachments, and sending.
 *
 * @package App\Modules\Mail\Presentation\Api
 */
final readonly class WebmailMessagesApiController
{
    use ApiResponseTrait;

    private const int MAX_ZIP_TOTAL_BYTES = 52428800; // 50 MB

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CurrentUser $currentUser,
        private WebmailAuthServiceInterface $authService,
        private WebmailMessageServiceInterface $messageService,
        private WebmailSenderServiceInterface $senderService,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * GET /api/v1/mail/webmail/mailboxes/{id}/messages
     */
    public function messages(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $params = $request->getQueryParams();

        $folder   = (string) ($params['folder'] ?? 'INBOX');
        $page     = max(1, (int) ($params['page'] ?? 1));
        $perPage  = min(100, max(1, (int) ($params['per_page'] ?? 25)));
        $query    = isset($params['q']) && $params['q'] !== '' ? (string) $params['q'] : null;

        $criteria = new MailSearchCriteriaDto(
            folder: $folder,
            query: $query,
            isUnreadOnly: ($params['unread_only'] ?? '0') === '1',
            isFlaggedOnly: ($params['flagged_only'] ?? '0') === '1',
            hasAttachmentsOnly: ($params['has_attachments'] ?? '0') === '1',
            sortField: (string) ($params['sort_field'] ?? 'date'),
            sortDirection: (string) ($params['sort_dir'] ?? 'desc'),
            listMode: (string) ($params['list_mode'] ?? 'flat')
        );

        try {
            $result = $this->messageService->fetchMessages($id, $userId, $criteria, $page, $perPage);
            return $this->jsonSuccess($this->responseFactory, $result);
        } catch (Exception $e) {
            error_log('[WebmailMessagesApiController] messages error: ' . $e->getMessage());
            return $this->jsonError(
                $this->responseFactory,
                'Failed to fetch messages.',
                500
            );
        }
    }

    /**
     * GET /api/v1/mail/webmail/mailboxes/{id}/messages/{uid}
     */
    public function messageDetail(ServerRequestInterface $request, int $id, string $uid): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $params = $request->getQueryParams();
        $folder = (string) ($params['folder'] ?? 'INBOX');
        $allowImages = ($params['allow_images'] ?? '0') === '1';

        try {
            $detail = $this->messageService->getMessageDetail($id, $userId, $folder, $uid, false, $allowImages);
            return $this->jsonSuccess($this->responseFactory, [
                'uid'         => $detail->summary->uid,
                'subject'     => $detail->summary->subject,
                'from_name'   => $detail->summary->fromName,
                'from_email'  => $detail->summary->fromEmail,
                'to'          => $detail->summary->to,
                'date'        => $detail->summary->date,
                'html_body'   => $detail->htmlBody,
                'text_body'   => $detail->textBody,
                'attachments' => array_map(static fn($a): array => [
                    'part_id'   => $a->partId,
                    'filename'  => $a->filename,
                    'mime_type' => $a->mimeType,
                    'size'      => $a->size,
                    'is_inline' => $a->isInline,
                ], $detail->attachments),
                'spf_status'  => $detail->spfStatus,
                'dkim_status' => $detail->dkimStatus,
                'dmarc_status'=> $detail->dmarcStatus,
                'has_blocked_images' => $detail->hasBlockedImages,
            ]);
        } catch (Exception $e) {
            error_log('[WebmailMessagesApiController] messageDetail error: ' . $e->getMessage());
            return $this->jsonError(
                $this->responseFactory,
                'Failed to load message detail.',
                500
            );
        }
    }

    /**
     * GET /api/v1/mail/webmail/mailboxes/{id}/messages/{uid}/parts/{partId}
     */
    public function downloadAttachment(
        ServerRequestInterface $request,
        int $id,
        string $uid,
        string $partId,
        ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $denied = $this->authorizeAttachmentDownload($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }

        $userId = (int) $this->currentUser->getId();
        $params = $request->getQueryParams();
        $folder = (string) ($params['folder'] ?? 'INBOX');
        $isInline = ($params['inline'] ?? '0') === '1';

        try {
            $part = $this->messageService->getMimePart($id, $userId, $folder, $uid, $partId);
            $filename = $part->filename ?? sprintf('attachment_%s.bin', $partId);
            $mimeLower = strtolower($part->mimeType);
            $isInlinePdf = $isInline && $mimeLower === 'application/pdf';
            $isInlineImg = $isInline && str_starts_with($mimeLower, 'image/') && $mimeLower !== 'image/svg+xml';
            $allowInline = $isInlinePdf || $isInlineImg;
            if ($isInlinePdf) {
                $csp = "default-src 'none'; object-src 'self'; img-src 'self' data:; "
                    . "style-src 'unsafe-inline'; frame-ancestors 'self'";
            } elseif ($isInlineImg) {
                $csp = "sandbox allow-same-origin; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'";
            } else {
                $csp = "sandbox; default-src 'none'";
            }

            $response = $this->responseFactory->createResponse(200)
                ->withHeader('Content-Type', $part->mimeType)
                ->withHeader(
                    'Content-Disposition',
                    $allowInline
                        ? ContentDispositionHeader::inline($filename)
                        : ContentDispositionHeader::attachment($filename)
                )
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Content-Security-Policy', $csp)
                ->withHeader('X-Frame-Options', $allowInline ? 'SAMEORIGIN' : 'DENY');
            $response->getBody()->write($part->content);

            return $response;
        } catch (Exception $e) {
            error_log('[WebmailMessagesApiController] downloadAttachment error: ' . $e->getMessage());
            return $this->jsonError(
                $this->responseFactory,
                'Failed to download attachment.',
                500
            );
        }
    }

    private function authorizeAttachmentDownload(
        ServerRequestInterface $request,
        ?PermissionContext $ctx
    ): ?ResponseInterface {
        $attr = $request->getAttribute('permission_context') ?? $request->getAttribute(PermissionContext::class);
        $effectiveCtx = $ctx ?? ($attr instanceof PermissionContext ? $attr : null);
        if (
            $this->permissionGuard === null
            || $effectiveCtx === null
            || !$effectiveCtx->isAuthenticated()
            || !$this->permissionGuard->canAction($effectiveCtx, 'webmail_download_attachment', 'webmail')
        ) {
            return $this->jsonError($this->responseFactory, 'Access denied to attachment download.', 403);
        }

        return null;
    }

    /**
     * GET /api/v1/mail/webmail/mailboxes/{id}/messages/{uid}/attachments-zip
     */
    public function downloadAttachmentsZip(
        ServerRequestInterface $request,
        int $id,
        string $uid,
        ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $denied = $this->authorizeAttachmentDownload($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }

        $userId = (int) $this->currentUser->getId();
        $params = $request->getQueryParams();
        $folder = (string) ($params['folder'] ?? 'INBOX');

        try {
            $detail = $this->messageService->getMessageDetail($id, $userId, $folder, $uid, false, false);
            $attachments = $detail->getDownloadableAttachments();
            if ($attachments === []) {
                $response = $this->jsonError($this->responseFactory, 'No downloadable attachments found.', 404);
            } else {
                $zipBinary = $this->buildZipArchiveBinary($id, $userId, $folder, $uid, $attachments);
                $safeUid = preg_replace('/[^a-zA-Z0-9_-]/', '', $uid) ?: 'mail';
                $response = $this->responseFactory->createResponse(200)
                    ->withHeader('Content-Type', 'application/zip')
                    ->withHeader(
                        'Content-Disposition',
                        ContentDispositionHeader::attachment("attachments-{$safeUid}.zip")
                    )
                    ->withHeader('X-Content-Type-Options', 'nosniff')
                    ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
                    ->withHeader('X-Frame-Options', 'DENY')
                    ->withHeader('Content-Length', (string) strlen($zipBinary));
                $response->getBody()->write($zipBinary);
            }
        } catch (\OverflowException $e) {
            error_log('[WebmailMessagesApiController] ZIP size limit exceeded: ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, 'Attachments exceed 50 MB archive limit.', 413);
        } catch (Exception $e) {
            error_log('[WebmailMessagesApiController] downloadAttachmentsZip error: ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, 'Failed to build attachments archive.', 500);
        }

        return $response;
    }

    /**
     * @param array<\App\Modules\Mail\Domain\Model\MailAttachmentDto> $attachments
     */
    private function buildZipArchiveBinary(
        int $mailboxId,
        int $userId,
        string $folder,
        string $uid,
        array $attachments
    ): string {
        $zipDir = dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'webmail_zip';
        if (!is_dir($zipDir) && !mkdir($zipDir, 0750, true) && !is_dir($zipDir)) {
            throw new \UnexpectedValueException('Unable to initialize ZIP staging directory.');
        }
        $tmpFile = SafeStoragePathResolver::resolveWritable(
            $zipDir,
            'webmail_zip_' . bin2hex(random_bytes(16)) . '.zip'
        );
        if ($tmpFile === null) {
            throw new \UnexpectedValueException('Unable to allocate temporary ZIP file.');
        }

        $zip = new \ZipArchive();
        $isOpen = false;
        try {
            if ($zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \UnexpectedValueException('Failed to initialize ZIP archive.');
            }
            $isOpen = true;

            $usedNames = [];
            $totalBytes = 0;
            foreach ($attachments as $index => $att) {
                $cleanName = $this->resolveUniqueZipEntryName($att->filename, $index + 1, $usedNames);
                $bytes = $att->content ?? $this->messageService->getMimePart(
                    $mailboxId, $userId, $folder, $uid, $att->partId
                )->content;
                $totalBytes += strlen($bytes);
                if ($totalBytes > self::MAX_ZIP_TOTAL_BYTES) {
                    throw new \OverflowException('Archive payload exceeds maximum allowed size.');
                }
                $zip->addFromString($cleanName, $bytes);
            }
            $zip->close();
            $isOpen = false;

            return (string) file_get_contents($tmpFile);
        } finally {
            if ($isOpen) {
                $zip->close();
            }
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    /**
     * @param array<string, bool> $usedNames
     */
    private function resolveUniqueZipEntryName(string $rawFilename, int $position, array &$usedNames): string
    {
        $base = basename(str_replace('\\', '/', $rawFilename));
        $sanitized = trim((string) preg_replace('/[^\w.\- ()]/u', '_', $base), '. ');
        $cleanName = ($sanitized !== '' && $sanitized !== '.' && $sanitized !== '..')
            ? $sanitized
            : ('attachment_' . $position);

        $candidate = $cleanName;
        $counter = 1;
        while (isset($usedNames[strtolower($candidate)])) {
            $counter++;
            $candidate = $counter . '_' . $cleanName;
        }
        $usedNames[strtolower($candidate)] = true;

        return $candidate;
    }

    /**
     * POST /api/v1/mail/webmail/mailboxes/{id}/send
     */
    public function send(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body   = (new RequestValidationService())->extractSanitizedBody($request);

        $to       = (array) ($body['to'] ?? []);
        $subject  = (string) ($body['subject'] ?? '');
        $htmlBody = (string) ($body['html_body'] ?? '');
        $textBody = (string) ($body['text_body'] ?? '');

        if ($to === []) {
            return $this->jsonValidation($this->responseFactory, [
                'to' => ['At least one recipient address is required.'],
            ]);
        }

        $mailboxes = $this->authService->getUserMailboxes($userId);
        $mbox = array_find(
            $mailboxes,
            static fn($m): bool => $m->id === $id
        );

        if ($mbox === null) {
            return $this->jsonError($this->responseFactory, 'Mailbox not found.', 404);
        }

        $safeHtmlBody = $htmlBody !== ''
            ? \App\Core\Security\Sanitizer\HtmlSanitizerService::sanitizeOutgoingEmail($htmlBody)
            : '';
        $msg = new MailOutgoingMessageDto(
            mailboxId: $id,
            fromEmail: $mbox->email,
            fromName: $mbox->fromName,
            to: $to,
            subject: $subject,
            htmlBody: $safeHtmlBody,
            textBody: $textBody !== '' ? $textBody : strip_tags($safeHtmlBody)
        );

        $res = $this->senderService->sendMessage($userId, $msg);
        if (!$res->isSuccess) {
            error_log('[WebmailMessagesApiController] send failed: ' . $res->message);
        }

        return $res->isSuccess
            ? $this->jsonSuccess($this->responseFactory, ['message_id' => $res->messageId])
            : $this->jsonError($this->responseFactory, 'Failed to send email message.', 502);
    }
}
