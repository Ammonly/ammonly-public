<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Service\HtmxEngineExtendedActionGateway;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Web\Dto\PendingTimerPresetDto;
use App\Core\Engine\Presentation\Web\Dto\SlaPauseRequestDto;
use App\Core\Engine\Presentation\Web\Dto\SmartCreateFromEmailDto;
use App\Core\Engine\Presentation\Web\Support\CompanyIsolationScopeResolver;
use App\Core\Engine\Presentation\Web\Support\HtmxTicketKbActionsHandler;
use App\Core\Engine\Presentation\Web\Support\KbVoteDeduplicator;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Modules\Workspace\Desk\Webmail\Application\Service\EmailSmartRecordExtractorService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatches HTMX requests for KB publication/search/voting, Webmail Smart Create,
 * SLA Pause, and Pending Timers with strict DTO validation, CBAC, and Helpdesk isolation.
 *
 * @package App\Core\Engine\Presentation\Web
 */
final readonly class HtmxTicketExtendedActionsDispatcher
{
    private const string ERR_DB_UNAVAILABLE = 'Database unavailable';
    private const string ERR_FORBIDDEN = 'Forbidden';
    private const string ERR_VALIDATION = 'Validation failed';
    private const string MODULE_TICKETS = 'tickets';
    private const string MODULE_EMAILS = 'emails';

    private RequestValidationService $validator;
    private HtmxTicketKbActionsHandler $kbHandler;

    public function __construct(
        private HtmxEngineRequestHandler $parent,
        ?RequestValidationService $validator = null,
        ?KbVoteDeduplicator $voteDeduplicator = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
        $this->kbHandler = new HtmxTicketKbActionsHandler(
            $this->parent,
            $this->validator,
            $voteDeduplicator
        );
    }

    public function route(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        if (preg_match('#^/htmx/engine/tickets/(\d+)/(publish-kb|sla-pause|pending-timer)$#', $path, $m)) {
            $id = (int) $m[1];

            return match ($m[2]) {
                'publish-kb'    => $this->kbHandler->handlePublishKb($r, $id, $ctx),
                'sla-pause'     => $this->handleSlaPause($r, $id, $ctx),
                'pending-timer' => $this->handlePendingPreset($r, $id, $ctx),
            };
        }

        return match (true) {
            $path === '/htmx/engine/knowledge_base/quick-search' => $this->kbHandler->handleKbQuickSearch($r, $ctx),
            (bool) preg_match('#^/htmx/engine/knowledge_base/(\d+)/vote$#', $path, $m)
                => $this->kbHandler->handleKbVote($r, (int) $m[1], $ctx),
            (bool) preg_match('#^/htmx/engine/emails/(\d+)/smart-create$#', $path, $m)
                => $this->handleSmartCreate($r, (int) $m[1], $ctx),
            default => null,
        };
    }

    private function handleSmartCreate(
        ServerRequestInterface $r,
        int $emailId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $method = $r->getMethod();
        if ($method !== 'GET' && $method !== 'POST') {
            return $this->parent->getFactory()->createResponse(405);
        }

        return $method === 'GET'
            ? $this->handleSmartCreateGet($r, $emailId, $ctx)
            : $this->handleSmartCreatePost($r, $emailId, $ctx);
    }

    private function handleSmartCreateGet(
        ServerRequestInterface $r,
        int $emailId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $queryTarget = $r->getQueryParams()['target_module'] ?? null;
        $targetModule = is_string($queryTarget) && trim($queryTarget) !== ''
            ? trim($queryTarget)
            : self::MODULE_TICKETS;
        if (preg_match('/^[a-z][a-z0-9_.]{0,63}$/', $targetModule) !== 1) {
            return $this->json(['error' => self::ERR_VALIDATION], 422);
        }
        $resolved = $this->authorizeSmartCreate($emailId, $targetModule, $ctx);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $extractor = $resolved->createEmailSmartExtractorService();

        return $this->renderTwigModal('webmail/modals/modal_webmail_smart_create.twig', [
            'email_id'          => $emailId,
            'target_module'     => $targetModule,
            'candidate'         => $extractor->extractCandidateData($emailId, $ctx),
            'supported_modules' => $extractor->getSupportedTargetModules(),
        ]);
    }

    private function handleSmartCreatePost(
        ServerRequestInterface $r,
        int $emailId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $validated = $this->validator->validateRequest($r, SmartCreateFromEmailDto::class);
        if (!$validated->isValid || !$validated->dto instanceof SmartCreateFromEmailDto) {
            return $this->json(['error' => self::ERR_VALIDATION, 'errors' => $validated->errors], 422);
        }
        $targetModule = $validated->dto->resolveTargetModule();
        $resolved = $this->authorizeSmartCreate($emailId, $targetModule, $ctx);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $extractor = $resolved->createEmailSmartExtractorService();
        $resolved->getGuard()->assertOperationMfaStepUp($ctx, $targetModule, 'create');

        return $this->executeSmartCreate(
            $r,
            $extractor,
            $targetModule,
            $emailId,
            $validated->dto->toOverridesArray(),
            $ctx
        );
    }

    private function authorizeSmartCreate(
        int $emailId,
        string $targetModule,
        PermissionContext $ctx,
    ): HtmxEngineExtendedActionGateway|ResponseInterface {
        if (!$ctx->isAuthenticated()) {
            return $this->json(['error' => self::ERR_FORBIDDEN], 403);
        }
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($targetModule, $ctx);
        } catch (PermissionDeniedException $e) {
            error_log('[HtmxTicketExtendedActionsDispatcher] Cross-tier smart-create denied: ' . $e->getMessage());

            return $this->json(['error' => self::ERR_FORBIDDEN], 403);
        }

        return $this->loadAuthorizedSmartCreateEmail($emailId, $targetModule, $ctx);
    }

    private function loadAuthorizedSmartCreateEmail(
        int $emailId,
        string $targetModule,
        PermissionContext $ctx,
    ): HtmxEngineExtendedActionGateway|ResponseInterface {
        $gw = $this->parent->getEngineApi()->getExtendedActionGateway();
        if (!$gw->isAvailable()) {
            return $this->json(['error' => self::ERR_DB_UNAVAILABLE], 503);
        }
        $guard = $gw->getGuard();
        $prefix = $gw->resolveActiveTierPrefix($ctx);
        $emailsTable = $prefix !== null ? $gw->resolveEmailsTable($prefix) : null;
        $hdCompanyId = $prefix !== null
            ? CompanyIsolationScopeResolver::resolve($guard, $ctx, $prefix, self::MODULE_EMAILS)
            : false;
        $canCreate = $prefix !== null
            && $emailsTable !== null
            && $guard->canView($ctx, self::MODULE_EMAILS, self::MODULE_EMAILS)
            && $guard->canAction($ctx, 'create', $targetModule)
            && $hdCompanyId !== false;
        if (!$canCreate) {
            return $this->json(['error' => self::ERR_FORBIDDEN], 403);
        }
        $emailRow = $gw->fetchScopedRow($emailsTable, $emailId, $prefix, $hdCompanyId);

        return match (true) {
            $emailRow === null || (int) ($emailRow['special_access'] ?? 1) !== 1
                => $this->json(['error' => 'Email not found'], 404),
            !$guard->canRecord($ctx, $emailRow + ['module_name' => self::MODULE_EMAILS], 'read')
                => $this->json(['error' => self::ERR_FORBIDDEN], 403),
            default => $gw,
        };
    }

    /** @param array<string, mixed> $overrides */
    private function executeSmartCreate(
        ServerRequestInterface $r,
        EmailSmartRecordExtractorService $extractor,
        string $targetModule,
        int $emailId,
        array $overrides,
        PermissionContext $ctx,
    ): ResponseInterface {
        try {
            $result = $extractor->createRecordFromEmail($targetModule, $emailId, $overrides, $ctx);
            $response = $this->json(['status' => 'ok', 'data' => $result], 201)
                ->withHeader('HX-Trigger', (string) json_encode(['smartRecordCreated' => $result]));
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->parent->getFactory(), $e, $r);
        } catch (PermissionDeniedException $e) {
            error_log('[HtmxTicketExtendedActionsDispatcher] Smart create denied: ' . $e->getMessage());
            $response = $this->json(['error' => self::ERR_FORBIDDEN], 403);
        } catch (InvalidArgumentException $e) {
            error_log('[HtmxTicketExtendedActionsDispatcher] Smart create invalid input: ' . $e->getMessage());
            $response = $this->json(['error' => 'Invalid target module or email payload.'], 422);
        }

        return $response;
    }

    private function handleSlaPause(ServerRequestInterface $r, int $ticketId, PermissionContext $ctx): ResponseInterface
    {
        $res = $this->authorizeTicketMutation($r, $ticketId, $ctx, 'sla_paused_at', 'SLA pause columns unavailable');
        if ($res instanceof ResponseInterface) {
            return $res;
        }
        [$gw, $table, $row] = $res;
        $validated = $this->validator->validateRequest($r, SlaPauseRequestDto::class);
        if (!$validated->isValid || !$validated->dto instanceof SlaPauseRequestDto) {
            return $this->json(['error' => self::ERR_VALIDATION, 'errors' => $validated->errors], 422);
        }
        $mode = $validated->dto->resolvedMode();
        $pause = $mode === 'pause' || ($mode === 'toggle' && empty($row['sla_paused_at']));
        $data = $gw->createSlaPauseService()->handleStatusTransition(
            $table,
            $ticketId,
            $pause ? 'awaiting_response' : 'in_progress'
        );

        return $this->json(['status' => 'ok', 'data' => $data], 200);
    }

    private function handlePendingPreset(ServerRequestInterface $r, int $id, PermissionContext $ctx): ResponseInterface
    {
        $res = $this->authorizeTicketMutation($r, $id, $ctx, 'pending_until', 'Pending columns unavailable');
        if ($res instanceof ResponseInterface) {
            return $res;
        }
        [$gw, $table, , $prefix, $hdCompanyId] = $res;
        $validated = $this->validator->validateRequest($r, PendingTimerPresetDto::class);
        if (!$validated->isValid || !$validated->dto instanceof PendingTimerPresetDto) {
            return $this->json(['error' => self::ERR_VALIDATION, 'errors' => $validated->errors], 422);
        }
        $hours = $validated->dto->resolvedHours();
        $status = $validated->dto->resolvedStatus();
        $until = date('Y-m-d H:i:s', time() + ($hours * 3600));
        $gw->updatePendingTimer($table, $id, $status, $until, $prefix, $hdCompanyId);
        $gw->createSlaPauseService()->handleStatusTransition($table, $id, $status);

        return $this->json(['status' => 'ok', 'data' => ['pending_until' => $until, 'ticket_status' => $status]], 200);
    }

    /**
     * @return ResponseInterface|array{
     *     0: HtmxEngineExtendedActionGateway, 1: string, 2: array<string, mixed>, 3: string, 4: ?int
     * }
     */
    private function authorizeTicketMutation(
        ServerRequestInterface $r,
        int $ticketId,
        PermissionContext $ctx,
        string $requiredColumn,
        string $missingColMsg,
    ): ResponseInterface|array {
        if ($r->getMethod() !== 'POST') {
            return $this->parent->getFactory()->createResponse(405);
        }
        $gw = $this->parent->getEngineApi()->getExtendedActionGateway();

        return !$gw->isAvailable()
            ? $this->json(['error' => self::ERR_DB_UNAVAILABLE], 503)
            : $this->loadAuthorizedMutableTicket($gw, $ticketId, $ctx, $requiredColumn, $missingColMsg);
    }

    /**
     * @return ResponseInterface|array{
     *     0: HtmxEngineExtendedActionGateway, 1: string, 2: array<string, mixed>, 3: string, 4: ?int
     * }
     */
    private function loadAuthorizedMutableTicket(
        HtmxEngineExtendedActionGateway $gw,
        int $ticketId,
        PermissionContext $ctx,
        string $requiredColumn,
        string $missingColMsg,
    ): ResponseInterface|array {
        $guard = $gw->getGuard();
        $prefix = $gw->resolveActiveTierPrefix($ctx);
        $table = $prefix !== null ? $gw->resolveTicketsTable($prefix) : null;
        $hdCompanyId = $prefix !== null
            ? CompanyIsolationScopeResolver::resolve($guard, $ctx, $prefix, self::MODULE_TICKETS)
            : false;
        $canEdit = $prefix !== null
            && $table !== null
            && $ctx->isAuthenticated()
            && $guard->canAction($ctx, 'edit', self::MODULE_TICKETS)
            && $hdCompanyId !== false;
        if (!$canEdit) {
            return $this->json(['error' => self::ERR_FORBIDDEN], 403);
        }
        $guard->assertOperationMfaStepUp($ctx, self::MODULE_TICKETS, 'edit');
        if (!$gw->hasTableColumn($table, $requiredColumn)) {
            return $this->json(['error' => $missingColMsg], 422);
        }
        $row = $gw->fetchScopedRow($table, $ticketId, $prefix, $hdCompanyId);

        return match (true) {
            $row === null || (int) ($row['special_access'] ?? 1) !== 1
                => $this->json(['error' => 'Ticket not found'], 404),
            !$guard->canRecord($ctx, $row + ['module_name' => self::MODULE_TICKETS], 'edit')
                => $this->json(['error' => self::ERR_FORBIDDEN], 403),
            default => [$gw, $table, $row, $prefix, $hdCompanyId],
        };
    }

    /** @param array<string, mixed> $vars */
    private function renderTwigModal(string $template, array $vars): ResponseInterface
    {
        $twig = $this->parent->getTwig();
        $res = $this->parent->getFactory()->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8');
        $res->getBody()->write($twig !== null ? $twig->render($template, $vars) : '');

        return $res;
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status): ResponseInterface
    {
        $res = $this->parent->getFactory()->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8');
        $res->getBody()->write((string) json_encode($payload));

        return $res;
    }
}
