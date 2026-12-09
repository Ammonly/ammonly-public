<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Web\Dto\TicketEmailLinkDto;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles HTMX routing and rendering for ticket-linked emails and email associations.
 *
 * @package App\Core\Engine\Presentation\Web
 */
final readonly class HtmxTicketEmailsDispatcher
{
    private const string TEMPLATE_TICKET_LINKED_EMAIL_CARD = 'engine/partials/ticket_linked_email_card.twig';
    private const string MIME_HTML_UTF8 = 'text/html; charset=UTF-8';
    private const string MIME_JSON_UTF8 = 'application/json; charset=UTF-8';

    private RequestValidationService $validator;

    /**
     * HtmxTicketEmailsDispatcher constructor.
     */
    public function __construct(
        private HtmxEngineRequestHandler $parent,
        private ?PermissionGuard $permissionGuard = null,
        ?RequestValidationService $validator = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    /**
     * Routes ticket-linked email operations (list, unlink, link, picker, rescan).
     */
    public function route(ServerRequestInterface $r, ?PermissionContext $ctx = null): ?ResponseInterface
    {
        if ($this->parent->getTwig() === null) {
            return null;
        }

        return $this->matchTicketEmailAction($this->parent->getPath(), $r, $ctx);
    }

    private function matchTicketEmailAction(
        string $path,
        ServerRequestInterface $r,
        ?PermissionContext $ctx = null
    ): ?ResponseInterface {
        if (!preg_match('#^/htmx/engine/([a-z0-9_]+)/(\d+)/emails(?:/(.+))?$#', $path, $m)) {
            return null;
        }

        $module = $m[1];
        $recordId = (int) $m[2];
        $sub = $m[3] ?? '';
        $context = $ctx ?? $this->parent->getContextFactory()->createFromRequest($r);
        if (!\App\Core\Engine\Application\Service\RecordEmailLinkService::supportsModule($module)
            || !$this->isAuthorizedForTicketEmailAction($module, $recordId, $sub, $context)
        ) {
            $code = \App\Core\Engine\Application\Service\RecordEmailLinkService::supportsModule($module) ? 403 : 404;
            return $this->parent->getFactory()->createResponse($code);
        }

        return match (true) {
            $sub === 'rescan' => $this->handleTicketEmailRescan($r, $module, $recordId, $context),
            str_starts_with($sub, 'unlink/') => $this->handleTicketEmailUnlink(
                $r,
                $module,
                $recordId,
                (int) substr($sub, 7),
                $context
            ),
            $sub === 'link' => $this->handleTicketEmailLink($r, $module, $recordId, $context),
            $sub === 'picker' => $this->handleTicketEmailPicker($r, $module, $recordId, $context),
            $sub === '' => $this->handleTicketEmailList($r, $module, $recordId, $context),
            default => null,
        };
    }

    private function isAuthorizedForTicketEmailAction(
        string $module,
        int $recordId,
        string $sub,
        PermissionContext $context
    ): bool {
        $crudService = $this->parent->getEngineApi()->getCrudService();
        $guard = $this->permissionGuard ?? $crudService->getGuard();
        $operation = match ($sub) {
            'rescan', 'link', 'picker' => 'edit',
            default => str_starts_with($sub, 'unlink/') ? 'edit' : 'read',
        };

        $record = null;
        try {
            $record = $crudService->read($module, $recordId, $context);
        } catch (\Exception $e) {
            error_log('[HtmxTicketEmailsDispatcher] Record authorization read failed: ' . $e->getMessage());
            $record = null;
        }

        if ($record === null) {
            return false;
        }
        $record['module_name'] = $module;

        return $operation !== 'edit'
            || ($guard->canRecord($context, $record, 'edit')
                && $crudService->canAccessRecord($module, $recordId, $context, 'edit'));
    }

    private function handleTicketEmailRescan(
        ServerRequestInterface $r,
        string                 $moduleName,
        int                    $recordId,
        PermissionContext      $context
    ): ResponseInterface {
        if ($r->getMethod() !== 'POST') {
            return $this->parent->getFactory()->createResponse(405);
        }

        $engineApi = $this->parent->getEngineApi();
        $rescanResult = $engineApi->rescanAndLinkEmailsForRecord($moduleName, $recordId, $context);
        $linkedEmails = $rescanResult['linked_emails'];
        $matchedCount = $rescanResult['matched_count'];
        $html = $this->renderTicketLinkedEmailCard($moduleName, $recordId, $context, $linkedEmails);

        $triggerPayload = json_encode(['emailRescanned' => ['matchedCount' => $matchedCount]]);

        return $this->createHtmlResponse($html)
            ->withHeader('X-Rescan-Matched', (string) $matchedCount)
            ->withHeader('HX-Trigger', is_string($triggerPayload) ? $triggerPayload : '{}');
    }

    private function handleTicketEmailUnlink(
        ServerRequestInterface $r,
        string                 $moduleName,
        int                    $recordId,
        int                    $emailId,
        PermissionContext      $context
    ): ResponseInterface {
        if ($r->getMethod() !== 'POST' && $r->getMethod() !== 'DELETE') {
            return $this->parent->getFactory()->createResponse(405);
        }

        $unlinked = $this->parent->getEngineApi()->unlinkEmailFromRecord(
            $moduleName,
            $recordId,
            $emailId,
            $context,
            $this->permissionGuard
        );
        if (!$unlinked) {
            return $this->parent->getFactory()->createResponse(403);
        }
        $html = $this->renderTicketLinkedEmailCard($moduleName, $recordId, $context);

        return $this->createHtmlResponse($html);
    }

    private function handleTicketEmailLink(
        ServerRequestInterface $r,
        string                 $moduleName,
        int                    $recordId,
        PermissionContext      $context
    ): ResponseInterface {
        if ($r->getMethod() !== 'POST') {
            return $this->parent->getFactory()->createResponse(405);
        }

        $validated = $this->validator->validateRequest($r, TicketEmailLinkDto::class);
        if (!$validated->isValid || !$validated->dto instanceof TicketEmailLinkDto) {
            return $this->createJsonResponse(['error' => 'Validation failed', 'errors' => $validated->errors], 422);
        }

        return $this->executeTicketEmailLink($moduleName, $recordId, $validated->dto->resolvedEmailId(), $context);
    }

    private function executeTicketEmailLink(
        string            $moduleName,
        int               $recordId,
        int               $emailId,
        PermissionContext $context,
    ): ResponseInterface {
        if ($emailId > 0) {
            $engineApi = $this->parent->getEngineApi();
            $linked = $engineApi->linkEmailToRecord(
                $moduleName,
                $recordId,
                $emailId,
                $context,
                $this->permissionGuard
            );
            if (!$linked) {
                return $this->parent->getFactory()->createResponse(403);
            }
            if (ModuleMetadata::matchesBootstrapCapability($moduleName, 'cross_tier_email_sync')) {
                $engineApi->syncCrmEmailToHelpdesk($emailId);
            }
        }

        return $this->createHtmlResponse($this->renderTicketLinkedEmailCard($moduleName, $recordId, $context));
    }

    private function handleTicketEmailPicker(
        ServerRequestInterface $r,
        string                 $moduleName,
        int                    $recordId,
        PermissionContext      $context
    ): ResponseInterface {
        if ($r->getMethod() !== 'GET') {
            return $this->parent->getFactory()->createResponse(405);
        }

        $queryParams = $r->getQueryParams();
        $query = isset($queryParams['q']) ? (string) $queryParams['q'] : null;
        $candidates = $this->parent->getEngineApi()->fetchAvailableEmailsToLink($moduleName, $query, 20, $context);

        $twig = $this->parent->getTwig();
        $html = $twig !== null ? $twig->render('engine/partials/modal_ticket_email_picker.twig', [
            'candidates' => $candidates,
            'ticket_id'  => $recordId,
            'query'      => $query ?? '',
        ]) : '';

        return $this->createHtmlResponse($html);
    }

    private function handleTicketEmailList(
        ServerRequestInterface $r,
        string                 $moduleName,
        int                    $recordId,
        PermissionContext      $context
    ): ResponseInterface {
        if ($r->getMethod() !== 'GET') {
            return $this->parent->getFactory()->createResponse(405);
        }

        $html = $this->renderTicketLinkedEmailCard($moduleName, $recordId, $context);

        return $this->createHtmlResponse($html);
    }

    /**
     * @param array<int, array<string, mixed>>|null $linkedEmails
     */
    private function renderTicketLinkedEmailCard(
        string            $moduleName,
        int               $recordId,
        PermissionContext $context,
        ?array            $linkedEmails = null
    ): string {
        $engineApi = $this->parent->getEngineApi();
        $twig = $this->parent->getTwig();
        if ($twig === null) {
            return '';
        }

        $linkedEmails ??= $engineApi->fetchLinkedEmailsForRecord($moduleName, $recordId, $context);
        $ticketCtx = $engineApi->fetchTicketEmailContext($moduleName, $recordId, $context);
        $mailboxes = $engineApi->fetchActiveMailboxes($context);

        return $twig->render(self::TEMPLATE_TICKET_LINKED_EMAIL_CARD, [
            'linked_emails'  => $linkedEmails,
            'linked_email'   => $linkedEmails[0] ?? null,
            'record_id'      => $recordId,
            'module_name'    => $moduleName,
            'ticket_context' => $ticketCtx,
            'mailboxes'      => $mailboxes,
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function createJsonResponse(array $payload, int $status): ResponseInterface
    {
        $res = $this->parent->getFactory()->createResponse($status)
            ->withHeader('Content-Type', self::MIME_JSON_UTF8);
        $res->getBody()->write((string) json_encode($payload));

        return $res;
    }

    private function createHtmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $res = $this->parent->getFactory()->createResponse($status)
            ->withHeader('Content-Type', self::MIME_HTML_UTF8);
        $res->getBody()->write($html);

        return $res;
    }
}
