<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Compose\WebmailAttachmentStagingService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Compose\WebmailCalendarInviteEnricher;
use App\Modules\Workspace\Desk\Emails\Application\Service\Compose\WebmailDocumentAttachmentEnricher;
use App\Modules\Workspace\Desk\Emails\Application\Service\Compose\WebmailTemplateLookupService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailMessageService;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\WebmailSenderServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Presentation\DTO\WebmailQuickTemplateSaveDto;
use App\Modules\Panel\System\Pdf\Application\Service\PdfExportAccessPolicy;
use App\Modules\Panel\System\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Shared\Infrastructure\Http\HtmxTriggerResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/** Handles Webmail HTMX interactions for email drafting and composing. */
final readonly class WebmailComposeHtmxController
{
    private const string TEMPLATE_ALERT = 'mail/webmail/partials/alert.twig';

    private WebmailAttachmentStagingService $stagingService;
    private WebmailCalendarInviteEnricher $calendarEnricher;
    private WebmailComposePrefillResolver $prefillResolver;
    private WebmailTemplateLookupService $templateLookupService;

    public function __construct(
        private TwigEnvironment $twig, private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory, private WebmailAuthService $authService,
        private WebmailMessageService $messageService, private WebmailSenderServiceInterface $senderService,
        private ?PdfGeneratorServiceInterface $pdfGenerator = null,
        ?WebmailAttachmentStagingService $stagingService = null,
        ?WebmailCalendarInviteEnricher $calendarEnricher = null,
        ?WebmailComposePrefillResolver $prefillResolver = null,
        ?WebmailTemplateLookupService $templateLookupService = null,
        private ?PermissionGuard $permissionGuard = null, private ?PermissionContextFactory $contextFactory = null,
        private ?WebmailDocumentAttachmentEnricher $documentEnricher = null,
    ) {
        $this->stagingService = $stagingService ?? new WebmailAttachmentStagingService(
            $this->authService, $this->pdfGenerator, null,
            null, null, null, $this->permissionGuard
        );
        $this->calendarEnricher = $calendarEnricher ?? new WebmailCalendarInviteEnricher(
            $this->twig, $this->currentUser, $this->stagingService, null, $this->permissionGuard
        );
        $this->prefillResolver = $prefillResolver ?? new WebmailComposePrefillResolver(
            $this->messageService, $this->stagingService
        );
        $this->templateLookupService = $templateLookupService
            ?? new WebmailTemplateLookupService(null, null, $this->permissionGuard);
    }

    /** Renders compose drawer partial with sanitized rich-text body and record authorization. */
    public function composeModal(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $permContext = $this->resolvePermissionContext($request);
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        $mailboxes = $this->authService->getUserMailboxes($userId);
        $params = $request->getQueryParams();
        [$module, $recordId, $templateId] = [
            trim((string) ($params['module'] ?? '')),
            isset($params['record_id']) ? (int) $params['record_id'] : 0,
            isset($params['template_id']) ? (int) $params['template_id'] : 0,
        ];
        if ($module !== '' && !$this->canViewModule($permContext, $module)) {
            [$module, $recordId, $templateId] = ['', 0, 0];
        }
        $templateModal = $this->tryRenderTemplateSelectionModal($module, $recordId, $templateId, $params, $permContext);
        if ($templateModal !== null) {
            return $templateModal;
        }
        $ticketId = isset($params['ticket_id']) ? (int) $params['ticket_id'] : 0;
        $mailboxId = isset($params['mailbox_id'])
            ? (int) $params['mailbox_id'] : $this->prefillResolver->resolveDefaultMailboxId($mailboxes);
        $prefillCtx = $this->prefillResolver->resolveComposePrefillContext($mailboxes, $mailboxId, $userId, $params);
        if (!empty($prefillCtx['matched_mailbox_id'])) {
            $mailboxId = (int) $prefillCtx['matched_mailbox_id'];
        }
        [$subject, $to, $cc, $bcc, $replyBody] = [
            (string) $prefillCtx['subject'], (string) $prefillCtx['to'],
            (string) $prefillCtx['cc'], (string) $prefillCtx['bcc'], (string) $prefillCtx['body'],
        ];
        $deferPdf = (strtolower($request->getHeaderLine('HX-Request')) === 'true'
            || strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest')
            && (string) ($params['sync_pdf'] ?? '') !== '1';
        [$to, $subject, $replyBody, $recordPreloaded, $bcc, $deferredStageUrl] = $this->enrichWithRecordAndPdf(
            $params, $module, $recordId,
            ['to' => $to, 'subject' => $subject, 'body' => $replyBody, 'bcc' => $bcc], $permContext, $deferPdf
        );
        $preloadedAttachments = array_merge($prefillCtx['preloaded_attachments'], $recordPreloaded);
        $this->appendRequestedDocumentAttachment($params, $preloadedAttachments, $subject, $permContext);
        $this->appendBulkRecipients((string) ($params['record_ids'] ?? ''), $module, $to, $bcc, $permContext);
        if ($templateId > 0) {
            [$subject, $replyBody] = $this->templateLookupService->compileTemplate(
                $templateId, $module, $recordId, $subject, $replyBody, $permContext
            );
        }
        $safeBody = $replyBody !== '' ? HtmlSanitizerService::sanitizeOutgoingEmail($replyBody) : '';

        return $this->htmlResponse($this->twig->render('mail/webmail/partials/compose_drawer.twig', [
            'mailboxes' => $mailboxes, 'mailbox_id' => $mailboxId, 'subject' => $subject,
            'to' => $to, 'cc' => $cc, 'bcc' => $bcc, 'body' => $safeBody,
            'ticket_id' => $ticketId > 0 ? $ticketId : null,
            'context_module' => $module, 'context_record_id' => $recordId > 0 ? $recordId : null,
            'is_centered_modal' => strtolower(trim((string) ($params['presentation'] ?? ''))) === 'modal',
            'in_reply_to' => $prefillCtx['in_reply_to'], 'references' => $prefillCtx['references'],
            'replied_folder' => $prefillCtx['replied_folder'], 'replied_uid' => $prefillCtx['replied_uid'],
            'existing_draft_uid' => $prefillCtx['existing_draft_uid'],
            'reply_to_email' => $prefillCtx['reply_to_email'] ?? '', 'priority' => $prefillCtx['priority'] ?? 3,
            'request_read_receipt' => !empty($prefillCtx['request_read_receipt']),
            'preloaded_attachments' => $preloadedAttachments,
            'available_templates' => $this->templateLookupService->findAvailableComposeTemplates($permContext),
            'deferred_pdf_stage_url' => $deferredStageUrl,
        ]));
    }

    /** Asynchronously generates and stages a record PDF chip after the compose drawer opens. */
    public function stageDeferredPdfAttachment(ServerRequestInterface $request): ResponseInterface
    {
        $permContext = $this->resolvePermissionContext($request);
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        $params = $request->getQueryParams();
        $module = trim((string) ($params['module'] ?? ''));
        $recordId = isset($params['record_id']) ? (int) $params['record_id'] : 0;
        $att = ($module !== '' && $recordId > 0 && $this->pdfGenerator !== null
            && $this->canViewModule($permContext, $module)
            && (new PdfExportAccessPolicy())->canExportModule($permContext, $this->permissionGuard, $module))
            ? $this->stagingService->generatePreloadedPdfAttachment($module, $recordId, $permContext) : null;

        return $this->htmlResponse(
            $att !== null
                ? $this->twig->render('mail/webmail/partials/compose_preloaded_chip.twig', ['att' => $att]) : ''
        );
    }

    /** Persists an authored compose snippet as a `#22 mail_templates` quick response. */
    public function quickSaveTemplate(ServerRequestInterface $request): ResponseInterface
    {
        $validation = (new RequestValidationService())->validateRequest($request, WebmailQuickTemplateSaveDto::class);
        $dto = $validation->dto;
        if (!$validation->isValid || !$dto instanceof WebmailQuickTemplateSaveDto) {
            return $this->renderAlertResponse('danger', 'Invalid quick response template payload.', 422);
        }
        $saved = $this->templateLookupService->saveQuickComposeTemplate(
            $dto->name, $dto->subject, $dto->bodyHtml,
            (int) $this->currentUser->getId(), $this->resolvePermissionContext($request)
        );
        if ($saved === null) {
            return $this->renderAlertResponse('danger', 'Access denied or empty quick response content.', 403);
        }
        [$escCode, $escSubj, $escHtml, $escName] = array_map(
            static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            [$saved['code'], $saved['subject'], $saved['body_html'], $saved['name']]
        );
        return $this->htmlResponse(
            '<button type="button" class="dropdown-item py-1 px-2 rounded btn-insert-email-template" '
            . 'data-template-code="' . $escCode . '" data-template-subject="' . $escSubj . '" '
            . 'data-template-html="' . $escHtml . '"><div class="fw-semibold extra-small text-truncate">'
            . $escName . '</div></button>',
            201
        );
    }

    /** @param array<string, mixed> $params */
    private function tryRenderTemplateSelectionModal(
        string $module, int $recordId, int $templateId, array $params, ?PermissionContext $permContext
    ): ?ResponseInterface {
        if ($module === '' || $recordId <= 0 || $templateId > 0 || !empty($params['skip_template_check'])) {
            return null;
        }
        $templates = $permContext !== null
            ? $this->templateLookupService->findActiveMailTemplatesForModule($module, $permContext)
            : $this->templateLookupService->findActiveMailTemplatesForModule($module);
        if ($templates === []) {
            return null;
        }
        return $this->htmlResponse($this->twig->render('mail/webmail/partials/modal_select_mail_template.twig', [
            'module' => $module, 'record_id' => $recordId,
            'attach_pdf' => (bool) ($params['attach_pdf'] ?? false), 'templates' => $templates,
        ]));
    }

    private function appendBulkRecipients(
        string $rawRecordIds, string $module, string &$to, string &$bcc, ?PermissionContext $permContext
    ): void {
        $recordIds = ($rawRecordIds !== '' && $module !== '')
            ? array_values(array_filter(array_map('intval', explode(',', $rawRecordIds))))
            : [];
        $bulkEmails = $recordIds !== []
            ? $this->stagingService->resolveBulkModuleEmails($module, $recordIds, $permContext)
            : [];
        if ($bulkEmails === []) {
            return;
        }
        if (count($bulkEmails) === 1) {
            $to = $to !== '' ? $to . ', ' . $bulkEmails[0] : $bulkEmails[0];
        } else {
            $bulkList = implode(', ', $bulkEmails);
            $bcc = $bcc !== '' ? $bcc . ', ' . $bulkList : $bulkList;
        }
    }

    /** Sends message drafted in compose drawer. */
    public function sendMessage(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = RequestValidationService::extractBody($request);
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $activeMbox = $this->findActiveMailbox($this->authService->getUserMailboxes($userId), $mailboxId);
        if ($activeMbox === null) {
            return $this->renderAlertResponse('danger', 'No valid sender mailbox selected.', 400);
        }
        try {
            $msg = $this->buildOutgoingMessage($mailboxId, $activeMbox, $body, $request, true);
        } catch (InvalidArgumentException $e) {
            error_log('[WebmailComposeHtmxController] sendMessage validation failed: ' . $e->getMessage());
            $msg = null;
        }
        if ($msg === null || ($msg->to === [] && $msg->cc === [] && $msg->bcc === [])) {
            $errMsg = $msg !== null
                ? 'Specify at least one message recipient.' : 'Invalid outgoing email parameters or attachment.';
            return $this->renderAlertResponse($msg !== null ? 'warning' : 'danger', $errMsg, 422);
        }
        $result = $this->senderService->sendMessage($userId, $msg);
        if ($result->isSuccess) {
            $this->stagingService->purgePreloadedAttachments($body, $userId);
            $this->stagingService->saveOutboundEmailRecord(
                $userId, $mailboxId, $activeMbox, ['to' => implode(', ', $msg->to)] + $body,
                $result->messageId, $this->resolvePermissionContext($request)
            );
        } else {
            error_log('[WebmailComposeHtmxController] sendMessage failed: ' . $result->message);
        }

        return $result->isSuccess
            ? $this->renderAlertResponse('success', 'Message sent successfully!')
                ->withHeader('HX-Trigger', 'mailMessageSent')
            : $this->renderAlertResponse('danger', 'Failed to send email message.', 500);
    }

    /** Saves or updates message draft in mailbox Drafts folder via IMAP APPEND. */
    public function saveDraft(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = RequestValidationService::extractBody($request);
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $activeMbox = $this->findActiveMailbox($this->authService->getUserMailboxes($userId), $mailboxId);
        if ($activeMbox === null) {
            return $this->htmlResponse(
                '<span class="text-danger extra-small"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>'
                . 'Select a sender mailbox to save draft.</span>'
            );
        }
        try {
            $draftUid = $this->senderService->saveDraft(
                $userId,
                $this->buildOutgoingMessage($mailboxId, $activeMbox, $body, $request, true)
            );
            $safeUid = htmlspecialchars($draftUid, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $badgeHtml = '<span class="text-success extra-small d-inline-flex align-items-center gap-1">'
                . '<i class="bi bi-cloud-check" aria-hidden="true"></i>Draft saved (#' . $safeUid . ')</span>'
                . '<input type="hidden" id="compose-existing-draft-uid" name="existing_draft_uid" '
                . 'value="' . $safeUid . '" hx-swap-oob="true">';

            return HtmxTriggerResponder::withTriggers(
                $this->htmlResponse($badgeHtml),
                ['webmailDraftSaved' => ['uid' => $draftUid]]
            );
        } catch (\Exception $e) {
            error_log('[WebmailComposeHtmxController] saveDraft failed: ' . $e->getMessage());
            return $this->htmlResponse(
                '<span class="text-danger extra-small"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>'
                . 'Draft save failed.</span>'
            );
        }
    }

    /**
     * @param array<string, mixed>                                          $params
     * @param array{to: string, subject: string, body: string, bcc: string} $draft
     * @return array{0: string, 1: string, 2: string, 3: array<int, array<string, string>>, 4: string, 5: string}
     */
    private function enrichWithRecordAndPdf(
        array $params, string $module, int $recordId, array $draft, ?PermissionContext $ctx, bool $deferPdf = false
    ): array {
        if ($module === '' || $recordId <= 0) {
            return [$draft['to'], $draft['subject'], $draft['body'], [], $draft['bcc'], ''];
        }
        if (in_array(strtolower($module), ['calendar', 'calendar_records'], true)) {
            $cal = $this->calendarEnricher->enrichWithCalendarInvite(
                $recordId, $params, $draft['to'], $draft['subject'], $draft['body'], $draft['bcc'], $ctx
            );
            return [$cal[0], $cal[1], $cal[2], $cal[3], $cal[4], ''];
        }
        $prefill = $this->stagingService->resolveModuleRecordPrefill($module, $recordId, $ctx);
        $to = ($draft['to'] === '' && $prefill['to'] !== '') ? $prefill['to'] : $draft['to'];
        $subject = ($draft['subject'] === '' && $prefill['subject'] !== '') ? $prefill['subject'] : $draft['subject'];
        $replyBody = $prefill['body'] !== '' ? $prefill['body'] . $draft['body'] : $draft['body'];
        $canPdf = (string) ($params['attach_pdf'] ?? '') === '1' && $this->pdfGenerator !== null
            && (new PdfExportAccessPolicy())->canExportModule($ctx, $this->permissionGuard, $module);
        $stageUrl = ($canPdf && $deferPdf)
            ? '/htmx/mail/compose/stage-pdf?module=' . rawurlencode($module) . '&record_id=' . $recordId : '';
        $att = ($canPdf && !$deferPdf)
            ? $this->stagingService->generatePreloadedPdfAttachment($module, $recordId, $ctx) : null;

        return [$to, $subject, $replyBody, $att !== null ? [$att] : [], $draft['bcc'], $stageUrl];
    }

    /** @param array<string, mixed> $params @param list<array<string, string>> $preloaded */
    private function appendRequestedDocumentAttachment(
        array $params, array &$preloaded, string &$subject, ?PermissionContext $permContext
    ): void {
        $docId = isset($params['attach_document_id']) ? (int) $params['attach_document_id'] : 0;
        if ($docId <= 0 || $this->documentEnricher === null) {
            return;
        }
        $staged = $this->documentEnricher->stageDocumentIfAuthorized($docId, $permContext);
        if ($staged['attachment'] !== null) {
            $preloaded[] = $staged['attachment'];
            $subject = ($subject === '' && $staged['document_name'] !== '') ? $staged['document_name'] : $subject;
        }
    }
    private function resolvePermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) { return $attr; }
        $canCreate = $this->permissionGuard !== null
            || $this->contextFactory !== null || is_array($request->getAttribute('user'));
        return $canCreate
            ? ($this->contextFactory ?? new PermissionContextFactory())->createFromRequest($request) : null;
    }
    private function canViewModule(?PermissionContext $permContext, string $module): bool
    {
        if ($permContext === null || !$permContext->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }
        $normalized = strtolower($module) === 'calendar_records' ? 'calendar' : $module;
        return $this->permissionGuard->canView($permContext, $normalized, $normalized);
    }

    /** @param array<string, mixed> $body */
    private function buildOutgoingMessage(
        int $mailboxId, UserMailbox $activeMbox, array $body, ServerRequestInterface $req, bool $keepTokens = false
    ): MailOutgoingMessageDto {
        return (new WebmailOutgoingPayloadMapper($this->stagingService))
            ->mapToOutgoingDto($mailboxId, $activeMbox, $body, $req, $keepTokens, (int) $this->currentUser->getId());
    }
    /** @param array<int, UserMailbox> $mailboxes */
    private function findActiveMailbox(array $mailboxes, int $mailboxId): ?UserMailbox
    { return array_find($mailboxes, static fn(UserMailbox $m): bool => $m->id === $mailboxId); }
    private function renderAlertResponse(string $type, string $message, int $status = 200): ResponseInterface
    {
        return $this->htmlResponse(
            $this->twig->render(self::TEMPLATE_ALERT, ['type' => $type, 'message' => $message]),
            $status
        );
    }
    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $res = $this->responseFactory->createResponse($status)->withHeader('Content-Type', 'text/html; charset=utf-8');
        $res->getBody()->write($html);
        return $res;
    }
}
