<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Application\DTO\WebmailMessagePartRequestDto;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailHtmlSanitizer;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailRichContentInspector;
use App\Modules\Workspace\Desk\Emails\Application\Service\MimeDecoderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailMessageService;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\WebmailSenderServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailAttachmentDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailVcardContactImporterInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client\ImapMimeParser;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use DomainException;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Handles HTMX attachment previews (images, PDF, text, nested .eml), MDN read-receipt dispatch,
 * and 1-click vCard (.vcf) contact imports.
 */
final readonly class WebmailAttachmentAndReceiptHtmxController
{
    private const int MAX_TEXT_PREVIEW_BYTES = 131072; // 128 KB
    private WebmailRichContentInspector $inspector;
    private RequestValidationService $requestValidator;

    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthServiceInterface $authService,
        private WebmailMessageService $messageService,
        private WebmailSenderServiceInterface $senderService,
        private ?WebmailVcardContactImporterInterface $vcardImporter = null,
    ) {
        $this->inspector = new WebmailRichContentInspector();
        $this->requestValidator = new RequestValidationService();
    }

    /** Renders centered attachment preview modal for images, PDF, plain text, and nested .eml files. */
    public function attachmentPreview(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $validation = $this->requestValidator->validateRequest($request, WebmailMessagePartRequestDto::class);
        $dto = $validation->dto;
        if (!$validation->isValid || $dto === null || $dto->partId === '') {
            return $this->renderAlert('danger', 'Invalid attachment preview parameters.', 400);
        }
        $mailboxId = $dto->mailboxId;
        $folder = $dto->resolvedFolder();
        $uid = $dto->uid;
        $partId = $dto->partId;

        try {
            $detail = $this->messageService->getMessageDetail($mailboxId, $userId, $folder, $uid, false, false);
            $att = $this->findAttachment($detail->attachments, $partId);
            if ($att === null) {
                $response = $this->renderAlert('warning', 'Attachment not found in message.', 404);
            } else {
                $content = $att->content ?? $this->messageService->getMimePart(
                    $mailboxId, $userId, $folder, $uid, $partId
                )->content;
                $kind = $this->inspector->resolvePreviewKind($att->mimeType, $att->filename) ?? 'binary';
                $viewData = $this->buildPreviewViewData($kind, $att, $content, $mailboxId, $folder, $uid);
                $response = $this->htmlResponse(
                    $this->twig->render('mail/webmail/partials/modal_attachment_preview.twig', $viewData)
                );
            }
        } catch (Exception $e) {
            error_log('[WebmailAttachmentAndReceiptHtmxController] attachmentPreview failed: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Failed to preview attachment.', 500);
        }

        return $response;
    }

    /** Dispatches an RFC 8098 MDN read receipt confirmation and marks message $MDNSent. */
    public function sendReadReceipt(ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->renderAlert('danger', 'Method not allowed.', 405);
        }
        $userId = (int) $this->currentUser->getId();
        $validation = $this->requestValidator->validateRequest($request, WebmailMessagePartRequestDto::class);
        $dto = $validation->dto;
        if (!$validation->isValid || $dto === null) {
            return $this->renderAlert('danger', 'Invalid message parameters.', 400);
        }

        try {
            $response = $this->executeReadReceiptSend($dto->mailboxId, $userId, $dto->resolvedFolder(), $dto->uid);
        } catch (Exception $e) {
            error_log('[WebmailAttachmentAndReceiptHtmxController] sendReadReceipt failed: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Failed to send read receipt confirmation.', 500);
        }

        return $response;
    }

    private function executeReadReceiptSend(
        int $mailboxId,
        int $userId,
        string $folder,
        string $uid
    ): ResponseInterface {
        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $detail = $this->messageService->getMessageDetail($mailboxId, $userId, $folder, $uid, false, false);
        $mdnTarget = $this->inspector->inspect($detail)['mdn_address'];
        if ($mdnTarget === null || !$this->isSafeMdnDispatch($detail, $mdnTarget)) {
            return $this->renderAlert('info', 'Read receipt cannot be sent for unverified or mismatched sender.');
        }

        $receiptText = sprintf(
            "Your message\r\n\r\n  To: %s\r\n  Subject: %s\r\n  Sent: %s\r\n\r\nwas displayed on %s.",
            $mailbox->email,
            $detail->summary->subject,
            $detail->summary->date,
            gmdate('Y-m-d H:i:s') . ' UTC'
        );
        $outgoing = new MailOutgoingMessageDto(
            mailboxId: $mailboxId,
            fromEmail: $mailbox->email,
            fromName: $mailbox->fromName,
            to: [$mdnTarget],
            subject: 'Displayed: ' . $detail->summary->subject,
            textBody: $receiptText,
            replyToMessageId: $detail->summary->messageId,
            isPlainTextOnly: true
        );

        $res = $this->senderService->sendMessage($userId, $outgoing);
        if (!$res->isSuccess) {
            error_log('[WebmailAttachmentAndReceiptHtmxController] MDN SMTP failed: ' . $res->message);
            return $this->renderAlert('danger', 'Failed to send read receipt.', 502);
        }

        $this->messageService->setFlags($mailboxId, $userId, $folder, [$uid], ['$MDNSent'], true);

        return $this->htmlResponse(
            '<div class="alert alert-success-subtle text-success py-1 px-2.5 mb-1 small">'
            . '<i class="bi bi-check2-circle me-1" aria-hidden="true"></i>'
            . 'Read receipt confirmation sent.</div>'
        );
    }

    private function isSafeMdnDispatch(MailMessageDetailDto $detail, string $mdnTarget): bool
    {
        $sender = trim($detail->summary->fromEmail);
        if (preg_match('/<([^>]+)>/', $sender, $m) === 1) {
            $sender = trim($m[1]);
        }
        $spfFail = strtolower(trim($detail->spfStatus)) === 'fail';
        $dmarcFail = strtolower(trim($detail->dmarcStatus)) === 'fail';

        return $sender !== '' && strcasecmp($mdnTarget, $sender) === 0 && !$spfFail && !$dmarcFail;
    }

    /** Imports a vCard (.vcf) attachment into the CRM Contacts module. */
    public function importVcardContact(
        ServerRequestInterface $request,
        ?PermissionContext $permContext = null
    ): ResponseInterface {
        if ($this->vcardImporter === null) {
            return $this->renderAlert('warning', 'Contacts importer is unavailable in this tier.', 422);
        }

        $userId = (int) $this->currentUser->getId();
        $validation = $this->requestValidator->validateRequest($request, WebmailMessagePartRequestDto::class);
        $dto = $validation->dto;
        if (!$validation->isValid || $dto === null || $dto->partId === '') {
            return $this->renderAlert('danger', 'Invalid vCard parameters.', 400);
        }

        try {
            $response = $this->executeVcardImport(
                $this->vcardImporter,
                $dto->mailboxId,
                $userId,
                $dto->resolvedFolder(),
                $dto->uid,
                $dto->partId,
                $permContext
            );
        } catch (DomainException $e) {
            error_log('[WebmailAttachmentAndReceiptHtmxController] vCard denied: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Contact import is not permitted or unavailable.', 403);
        } catch (Exception $e) {
            error_log('[WebmailAttachmentAndReceiptHtmxController] vCard import failed: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Failed to import vCard contact.', 500);
        }

        return $response;
    }

    private function executeVcardImport(
        WebmailVcardContactImporterInterface $importer,
        int $mailboxId,
        int $userId,
        string $folder,
        string $uid,
        string $partId,
        ?PermissionContext $permContext
    ): ResponseInterface {
        $detail = $this->messageService->getMessageDetail($mailboxId, $userId, $folder, $uid, false, false);
        $att = $this->findAttachment($detail->attachments, $partId);
        $raw = ($att !== null && $att->content !== null)
            ? $att->content
            : $this->messageService->getMimePart($mailboxId, $userId, $folder, $uid, $partId)->content;

        $parsed = $this->inspector->parseSingleVcard($raw, $partId);
        if ($parsed === null) {
            return $this->renderAlert('warning', 'Unable to parse vCard contact data.', 422);
        }

        $imported = $importer->importContact($parsed, $userId, $permContext);
        $safeName = htmlspecialchars($imported['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $label = $imported['created'] ? 'Added to Contacts:' : 'Already in Contacts:';

        return $this->htmlResponse(
            '<span class="badge bg-success-subtle text-success py-1 px-2">'
            . '<i class="bi bi-person-check-fill me-1" aria-hidden="true"></i>'
            . $label . ' ' . $safeName . ' (#' . $imported['id'] . ')</span>'
        )->withHeader('HX-Trigger', '{"relationsUpdated": true}');
    }

    /** @param array<MailAttachmentDto> $attachments */
    private function findAttachment(array $attachments, string $partId): ?MailAttachmentDto
    {
        return array_find(
            $attachments,
            static fn(MailAttachmentDto $a): bool => $a->partId === $partId
        );
    }

    /** @return array<string, mixed> */
    private function buildPreviewViewData(
        string $kind,
        MailAttachmentDto $att,
        string $content,
        int $mailboxId,
        string $folder,
        string $uid
    ): array {
        $basePath = (new TierPrefixResolver())->resolveTier()->baseUri();
        $downloadUrl = sprintf(
            '%s/api/v1/mail/webmail/mailboxes/%d/messages/%s/parts/%s?folder=%s',
            $basePath,
            $mailboxId,
            rawurlencode($uid),
            rawurlencode($att->partId),
            rawurlencode($folder)
        );
        $data = [
            'kind'         => $kind,
            'filename'     => $att->filename,
            'mime_type'    => $att->mimeType,
            'size_label'   => $att->getFormattedSize(),
            'download_url' => $downloadUrl,
            'inline_url'   => $downloadUrl . '&inline=1',
            'image_uri'    => null,
            'text_preview' => null,
            'eml_detail'   => null,
        ];

        if ($kind === 'image') {
            $data['image_uri'] = sprintf('data:%s;base64,%s', $att->mimeType, base64_encode($content));
        } elseif ($kind === 'text') {
            $sliced = substr($content, 0, self::MAX_TEXT_PREVIEW_BYTES);
            $data['text_preview'] = mb_convert_encoding($sliced, 'UTF-8', 'UTF-8');
        } elseif ($kind === 'eml') {
            $parser = new ImapMimeParser(new MimeDecoderService());
            $nested = $parser->parseMessage(
                $content,
                new MailMessageSummaryDto($uid . '_' . $att->partId, null, $att->filename, '', '', folder: $folder)
            );
            $sanitized = (new MailHtmlSanitizer())->sanitize($nested->htmlBody, false);
            $emlBodyHtml = trim($sanitized['html']) !== ''
                ? $sanitized['html']
                : '<pre>' . htmlspecialchars($nested->textBody, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
            $cspMeta = '<meta http-equiv="Content-Security-Policy" content="'
                . "default-src 'none'; style-src 'self' 'unsafe-inline'; font-src 'self'; "
                . "img-src data: cid:; media-src 'none'; base-uri 'none'; form-action 'none';" . '">';
            $srcdoc = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">' . $cspMeta
                . '<link rel="stylesheet" href="/assets/css/webmail-iframe.css"></head><body>'
                . $emlBodyHtml . '</body></html>';
            $data['eml_detail'] = [
                'subject' => $nested->summary->subject,
                'from'    => $nested->summary->fromName ?: $nested->summary->fromEmail,
                'to'      => implode(', ', $nested->summary->to),
                'date'    => $nested->summary->date,
                'srcdoc'  => $srcdoc,
            ];
        }

        return $data;
    }

    private function renderAlert(string $type, string $message, int $status = 200): ResponseInterface
    {
        $html = $this->twig->render('mail/webmail/partials/alert.twig', [
            'type'    => $type,
            'class'   => 'm-2',
            'message' => $message,
        ]);

        return $this->htmlResponse($html, $status);
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);

        return $response;
    }
}
