<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Modules\Panel\Automation\Integrations\Application\Service\EmailSecurityScanner;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailContextAssociationServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailContextWorkspaceResolverInterface;
use App\Modules\Workspace\Desk\Emails\Application\DTO\WebmailTrustSenderDto;
use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailRichContentInspector;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailFolderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailMessageService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\User\CurrentUser;

/** Handles Webmail HTMX interactions for message preview, security analysis, and CRM relations. */
final readonly class WebmailMessageDetailHtmxController
{
    private const string TEMPLATE_ALERT = 'mail/webmail/partials/alert.twig';
    private const string TEMPLATE_PREVIEW = 'mail/webmail/partials/message_preview.twig';

    private WebmailMessageRelationsHtmxController $relationsController;

    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailMessageService $messageService,
        private ?EmailSecurityScanner $securityScanner = null,
        private ?EmailContextAssociationServiceInterface $associationService = null,
        private ?EmailContextWorkspaceResolverInterface $crmResolver = null,
        ?WebmailMessageRelationsHtmxController $relationsController = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?WebmailFolderService $folderService = null,
    ) {
        $this->relationsController = $relationsController ?? new WebmailMessageRelationsHtmxController(
            $this->twig, $this->currentUser, $this->responseFactory,
            $this->associationService, $this->crmResolver, $this->contextFactory
        );
    }

    /** Renders message detail view partial for reading panel. */
    public function messagePreview(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $params = $request->getQueryParams();

        $mailboxId = (int) ($params['mailbox_id'] ?? 0);
        $folder = trim((string) ($params['folder'] ?? '')) ?: 'INBOX';
        $uid = (string) ($params['uid'] ?? '');
        if ($mailboxId <= 0 || $uid === '') {
            return $this->htmlResponse($this->twig->render('mail/webmail/partials/empty_preview.twig', [
                'message' => 'Select a message from the list.',
            ]));
        }

        $charsetOverride = (new MailCharsetConverter())->normalizeOverrideCharset(
            isset($params['charset_override']) ? (string) $params['charset_override'] : null
        );

        return $this->renderPreviewForUid($mailboxId, $userId, $folder, $uid, [
            'allow_images'     => (bool) ($params['allow_images'] ?? false),
            'persist_trust'    => false,
            'view_format'      => strtolower((string) ($params['view_format'] ?? 'html')) === 'text' ? 'text' : 'html',
            'paper_theme'      => strtolower((string) ($params['paper_theme'] ?? 'auto')),
            'charset_override' => $charsetOverride,
            'reader_dir'       => $this->normalizeReaderDir((string) ($params['reader_dir'] ?? 'auto')),
        ], $request);
    }

    /** Explicitly trusts remote images for a message sender via POST and refreshes preview. */
    public function trustSender(ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->htmlResponse($this->twig->render(self::TEMPLATE_ALERT, [
                'type' => 'danger', 'class' => 'm-3', 'message' => 'Method not allowed.',
            ]), 405);
        }

        $userId = (int) $this->currentUser->getId();
        $validated = (new RequestValidationService())->validateRequest($request, WebmailTrustSenderDto::class);
        /** @var WebmailTrustSenderDto|null $dto */
        $dto = $validated->dto;
        $mailboxId = $dto !== null ? $dto->mailboxId : 0;
        $rawFolder = $dto !== null ? trim($dto->folder) : '';
        $folder = $rawFolder !== '' ? $rawFolder : 'INBOX';
        $uid = $dto !== null ? $dto->uid : '';

        if (!$validated->isValid || $mailboxId <= 0 || $uid === '') {
            return $this->htmlResponse($this->twig->render(self::TEMPLATE_ALERT, [
                'type' => 'danger', 'class' => 'm-3', 'message' => 'Invalid message parameters.',
            ]), 400);
        }

        return $this->renderPreviewForUid($mailboxId, $userId, $folder, $uid, [
            'allow_images' => true, 'persist_trust' => true,
        ], $request);
    }

    /** @param array<string, mixed> $options */
    private function renderPreviewForUid(
        int $mailboxId, int $userId, string $folder, string $uid,
        array $options = [], ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        $allowImages = (bool) ($options['allow_images'] ?? false);
        $persistTrust = (bool) ($options['persist_trust'] ?? false);
        $charset = isset($options['charset_override']) && is_string($options['charset_override'])
            ? $options['charset_override'] : null;
        try {
            $detail = $charset !== null
                ? $this->messageService->getMessageDetail(
                    $mailboxId, $userId, $folder, $uid, false, $allowImages, $charset
                )
                : $this->messageService->getMessageDetail($mailboxId, $userId, $folder, $uid, false, $allowImages);
            $fromEmail = $detail->summary->fromEmail;
            $cleanFrom = $this->messageService->normalizeSenderEmail($fromEmail);
            $senderIp = $this->extractSenderIp($detail->headers);
            if ($persistTrust && $cleanFrom !== '') {
                $this->messageService->trustSenderImages(
                    $userId, $cleanFrom, WebmailMessageService::TRUSTED_IMAGES_CACHE_TTL, $mailboxId, $uid, $senderIp
                );
            }
            $isTrusted = $cleanFrom !== ''
                && $this->messageService->isSenderImagesTrusted($userId, $cleanFrom, $senderIp);

            return $this->htmlResponse($this->twig->render(self::TEMPLATE_PREVIEW, [
                'base_path' => $this->resolveBasePath($request),
                'detail' => $detail, 'mailbox_id' => $mailboxId, 'folder' => $folder, 'uid' => $uid,
                'allow_images' => $allowImages || $isTrusted,
                'sender_classification' => $this->classifySenderOrFallback($fromEmail),
                'rich_content' => (new WebmailRichContentInspector())->inspect($detail),
                'view_format' => $options['view_format'] ?? 'html',
                'paper_theme' => $options['paper_theme'] ?? 'auto',
                'charset_override' => $charset,
                'supported_charsets' => MailCharsetConverter::SUPPORTED_OVERRIDE_CHARSETS,
                'reader_dir' => $options['reader_dir'] ?? 'auto',
                'target_folders' => $this->resolveMailboxFlatFolders($userId, $mailboxId),
                'initial_relations' => $this->relationsController->resolveInlineRelationsContext(
                    $request, $mailboxId, $folder, $uid, $userId
                ),
            ]));
        } catch (Exception $e) {
            error_log('[WebmailMessageDetailHtmxController] messagePreview failed: ' . $e->getMessage());
            return $this->htmlResponse($this->twig->render(self::TEMPLATE_ALERT, [
                'type' => 'danger', 'class' => 'm-3', 'message' => 'Failed to fetch message.',
            ]));
        }
    }

    /** @return array<string, mixed> */
    private function classifySenderOrFallback(string $email): array
    {
        return $this->crmResolver?->classifySender($email) ?? [
            'is_internal' => false, 'is_known' => false, 'type' => 'unknown', 'type_label' => 'Unknown', 'name' => null,
        ];
    }

    private function normalizeReaderDir(string $dir): string
    {
        $clean = strtolower(trim($dir));
        return in_array($clean, ['ltr', 'rtl', 'auto'], true) ? $clean : 'auto';
    }

    /** @return list<array{path: string, name: string}> */
    private function resolveMailboxFlatFolders(int $userId, int $mailboxId): array
    {
        if ($this->folderService === null) {
            return [];
        }
        try {
            return $this->flattenFolderNodes($this->folderService->getMailboxFolders($mailboxId, $userId, true));
        } catch (Exception $e) {
            error_log('[WebmailMessageDetailHtmxController] Folder lookup failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param array<int, MailFolderDto> $nodes
     * @return list<array{path: string, name: string}>
     */
    private function flattenFolderNodes(array $nodes, string $prefix = ''): array
    {
        $flat = [];
        foreach ($nodes as $f) {
            $label = $prefix !== '' ? $prefix . ' / ' . $f->getDisplayName() : $f->getDisplayName();
            $flat[] = ['path' => $f->path, 'name' => $label];
            if ($f->children !== []) {
                $flat = array_merge($flat, $this->flattenFolderNodes($f->children, $label));
            }
        }

        return $flat;
    }

    /** Performs asynchronous security verification of an email (IP, Domain/SPF/DKIM, Links). */
    public function messageSecurityCheck(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $params = $request->getQueryParams();
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);
        $folder = trim((string) ($params['folder'] ?? '')) ?: 'INBOX';
        $uid = (string) ($params['uid'] ?? '');
        if ($mailboxId <= 0 || $uid === '') {
            return $this->htmlResponse('');
        }

        try {
            $detail = $this->messageService->getMessageDetail($mailboxId, $userId, $folder, $uid, false, false);
            $fromAddress = (!empty($detail->summary->fromName)
                && $detail->summary->fromName !== $detail->summary->fromEmail)
                ? sprintf('"%s" <%s>', $detail->summary->fromName, $detail->summary->fromEmail)
                : $detail->summary->fromEmail;
            $scanner = $this->securityScanner ?? new EmailSecurityScanner();
            $senderIp = $this->extractSenderIp($detail->headers);
            $security = $scanner->scanEmail(
                $fromAddress, $senderIp, $this->extractUrls($detail->htmlBody, $detail->textBody), $detail->headers
            );
            $cleanFrom = $this->messageService->normalizeSenderEmail($detail->summary->fromEmail);
            $this->messageService->promoteScanThreatsToReputation(
                $security, $cleanFrom, $senderIp, $userId, $mailboxId, $uid
            );

            return $this->htmlResponse($this->twig->render(
                'mail/webmail/partials/security_banner.twig',
                array_merge($security, [
                    'base_path' => $this->resolveBasePath($request),
                    'mailbox_id' => $mailboxId, 'folder' => $folder, 'uid' => $uid,
                    'sender_classification' => $this->classifySenderOrFallback($detail->summary->fromEmail),
                ])
            ));
        } catch (Exception $e) {
            error_log('[WebmailMessageDetailHtmxController] messageSecurityCheck failed: ' . $e->getMessage());
            return $this->htmlResponse(
                '<div class="alert alert-secondary-subtle webmail-security-alert webmail-outlook-callout mb-0">'
                . '<div class="webmail-callout-summary d-flex align-items-center gap-2">'
                . '<span class="webmail-callout-icon webmail-callout-icon--secondary flex-shrink-0">'
                . '<i class="bi bi-shield" aria-hidden="true"></i></span>'
                . '<div class="webmail-callout-text">Verification skipped: message unavailable.</div></div></div>'
            );
        }
    }

    public function messageRelations(ServerRequestInterface $req): ResponseInterface
    { return $this->relationsController->messageRelations($req); }
    public function messageRelationsLink(ServerRequestInterface $req): ResponseInterface
    { return $this->relationsController->messageRelationsLink($req); }
    public function messageRelationsDetect(ServerRequestInterface $req): ResponseInterface
    { return $this->relationsController->messageRelationsDetect($req); }
    public function messageRelationsUnlink(ServerRequestInterface $req): ResponseInterface
    { return $this->relationsController->messageRelationsUnlink($req); }
    public function messageRelationsSearch(ServerRequestInterface $req): ResponseInterface
    { return $this->relationsController->messageRelationsSearch($req); }

    /** Renders raw message source modal or returns raw RFC822 EML download. */
    public function messageSource(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $params = $request->getQueryParams();
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);
        $folder = trim((string) ($params['folder'] ?? 'INBOX'));
        $uid = trim((string) ($params['uid'] ?? ''));
        if ($mailboxId <= 0 || $uid === '') {
            return $this->htmlResponse($this->twig->render(self::TEMPLATE_ALERT, [
                'type' => 'danger', 'class' => 'm-3', 'message' => 'Invalid message parameters.',
            ]), 400);
        }
        try {
            $source = $this->messageService->getRawMessageSource($mailboxId, $userId, $folder, $uid);
            return ((string) ($params['download'] ?? '') === '1')
                ? $this->createEmlDownloadResponse($source, $uid)
                : $this->renderMessageSourceModalResponse($request, $source, $mailboxId, $folder, $uid);
        } catch (Exception $e) {
            error_log('[WebmailMessageDetailHtmxController] messageSource failed: ' . $e->getMessage());
            return $this->htmlResponse($this->twig->render(self::TEMPLATE_ALERT, [
                'type' => 'danger', 'class' => 'm-3', 'message' => 'Failed to retrieve message source.',
            ]), 500);
        }
    }

    private function createEmlDownloadResponse(string $source, string $uid): ResponseInterface
    {
        $safeUid = preg_replace('/[^a-zA-Z0-9_-]/', '', $uid) ?: 'raw';
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'message/rfc822; charset=utf-8')
            ->withHeader('Content-Disposition', ContentDispositionHeader::attachment('message-' . $safeUid . '.eml'))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Length', (string) strlen($source));
        $response->getBody()->write($source);
        return $response;
    }

    private function renderMessageSourceModalResponse(
        ServerRequestInterface $req, string $source, int $mboxId, string $folder, string $uid
    ): ResponseInterface {
        $dlUrl = $this->resolveBasePath($req) . '/htmx/mail/message/source?mailbox_id=' . $mboxId
            . '&folder=' . rawurlencode($folder) . '&uid=' . rawurlencode($uid) . '&download=1';
        return $this->htmlResponse($this->twig->render('mail/webmail/partials/modal_message_source.twig', [
            'mailbox_id' => $mboxId, 'folder' => $folder, 'uid' => $uid,
            'source' => $source, 'size_bytes' => strlen($source), 'download_url' => $dlUrl,
        ]));
    }

    /** @param array<string, mixed> $headers */
    private function extractSenderIp(array $headers): ?string
    {
        foreach ((array) ($headers['received'] ?? []) as $line) {
            $raw = (string) $line;
            if (
                $raw !== ''
                && preg_match('/\[?(\d{1,3}(?:\.\d{1,3}){3}|[a-f0-9:]{3,39})\]?/i', $raw, $m) === 1
                && filter_var($m[1], FILTER_VALIDATE_IP) !== false
            ) {
                return $m[1];
            }
        }

        return null;
    }

    /** @return array<string> */
    private function extractUrls(string $html, string $text): array
    {
        if (!preg_match_all('/https?:\/\/[^\s<>"\'\)]+/i', $html . ' ' . $text, $matches)) {
            return [];
        }
        $urls = [];
        foreach ($matches[0] as $url) {
            $trimmed = rtrim($url, '.,;:!?');
            if (filter_var($trimmed, FILTER_VALIDATE_URL)) {
                $urls[$trimmed] = true;
            }
        }
        return array_keys($urls);
    }

    private function resolveBasePath(?ServerRequestInterface $request): string
    {
        if ($request !== null && is_string($attr = $request->getAttribute('base_path'))) {
            return rtrim($attr, '/');
        }
        $rx = '#^/(' . implode('|', TierRegistry::names()) . ')(?=/|$)#i';
        $hxPath = $request !== null ? (string) parse_url($request->getHeaderLine('HX-Current-URL'), PHP_URL_PATH) : '';
        foreach ($request !== null ? [$request->getUri()->getPath(), $hxPath] : [] as $p) {
            if (preg_match($rx, $p, $m) === 1) {
                return '/' . strtolower($m[1]);
            }
        }
        $global = $this->twig->getGlobals()['base_path'] ?? '';

        return is_string($global) ? rtrim($global, '/') : '';
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);
        return $response;
    }

    private function unlockSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}
