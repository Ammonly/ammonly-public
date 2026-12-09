<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\HtmxEngineExtendedActionGateway;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Web\Dto\RecordLockToggleDto;
use App\Core\Engine\Presentation\Web\Dto\RecordMergeRequestDto;
use App\Core\Engine\Presentation\Web\Dto\TicketSplitRequestDto;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatches HTMX requests for Universal Record Merge, Record Lock/Unlock, and Ticket Split
 * with strict DTO validation, CBAC & BOLA enforcement, delegating Sync Audit and Ticket Extended routes.
 *
 * @package App\Core\Engine\Presentation\Web
 */
final readonly class HtmxRecordMergeDispatcher
{
    private const string ERR_FORBIDDEN = 'Forbidden';
    private const string ERR_VALIDATION = 'Validation failed';

    private RequestValidationService $validator;

    public function __construct(
        private HtmxEngineRequestHandler $parent,
        ?RequestValidationService $validator = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function route(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();

        return match (true) {
            (bool) preg_match('#^/htmx/engine/([a-z0-9_]+)/merge$#', $path, $m)
                => $this->handleMerge($r, $m[1], $ctx),
            (bool) preg_match('#^/htmx/engine/([a-z0-9_]+)/(\d+)/lock$#', $path, $m)
                => $this->handleLockToggle($r, $m[1], (int) $m[2], $ctx),
            (bool) preg_match('#^/htmx/engine/([a-z0-9_]+)/(\d+)/split$#', $path, $m)
                => $this->handleTicketSplit($r, $m[1], (int) $m[2], $ctx),
            default => (new HtmxRecordSyncAuditDispatcher($this->parent, $this->validator))->route($r, $ctx)
                ?? (new HtmxTicketExtendedActionsDispatcher($this->parent, $this->validator))->route($r, $ctx),
        };
    }

    private function handleMerge(
        ServerRequestInterface $r,
        string $moduleName,
        PermissionContext $ctx,
    ): ResponseInterface {
        $resolved = $this->authorizeMergeContext($moduleName, $ctx);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        [$gw, $crudService, $moduleMeta] = $resolved;
        if ($r->getMethod() === 'GET') {
            return $this->renderMergeModal($r, $moduleName, $crudService, $ctx);
        }

        return $r->getMethod() === 'POST'
            ? $this->executeRecordMerge($r, $moduleName, $moduleMeta, $gw, $ctx)
            : $this->parent->getFactory()->createResponse(405);
    }

    /**
     * @return ResponseInterface|array{0: HtmxEngineExtendedActionGateway, 1: UniversalCrudService, 2: ModuleMetadata}
     */
    private function authorizeMergeContext(string $moduleName, PermissionContext $ctx): ResponseInterface|array
    {
        $gw = $this->parent->getEngineApi()->getExtendedActionGateway();
        if (!$gw->isAvailable()) {
            return $this->createJsonResponse(['error' => 'Database unavailable'], 503);
        }
        $crudService = $this->parent->getEngineApi()->getCrudService();
        $guard = $gw->getGuard();
        $canMerge = $ctx->isAuthenticated()
            && $guard->canView($ctx, $moduleName, $moduleName)
            && $guard->canAction($ctx, 'merge_records', $moduleName);
        if (!$canMerge) {
            return $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
        }
        $moduleMeta = $this->resolveModuleMetadata($moduleName);

        return $moduleMeta !== null
            ? [$gw, $crudService, $moduleMeta]
            : $this->createJsonResponse(['error' => 'Module not found'], 404);
    }

    private function renderMergeModal(
        ServerRequestInterface $r,
        string $moduleName,
        UniversalCrudService $crudService,
        PermissionContext $ctx,
    ): ResponseInterface {
        $query = $r->getQueryParams();
        $rawIds = isset($query['ids']) && is_string($query['ids']) ? explode(',', $query['ids']) : [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn(int $i) => $i > 0)));
        $records = [];
        foreach ($ids as $id) {
            try {
                $rec = $crudService->read($moduleName, $id, $ctx);
                if ($rec !== []) {
                    $records[] = $rec;
                }
            } catch (Exception $e) {
                error_log('[HtmxRecordMergeDispatcher] Merge modal read failed: ' . $e->getMessage());
            }
        }
        $twig = $this->parent->getTwig();
        $html = $twig !== null ? $twig->render('engine/modals/modal_record_merge.twig', [
            'module_name' => $moduleName, 'records' => $records, 'master_id' => $records[0]['id'] ?? 0,
        ]) : '';

        return $this->createHtmlResponse($html);
    }

    private function executeRecordMerge(
        ServerRequestInterface $r,
        string $moduleName,
        ModuleMetadata $moduleMeta,
        HtmxEngineExtendedActionGateway $gw,
        PermissionContext $ctx,
    ): ResponseInterface {
        $validated = $this->validator->validateRequest($r, RecordMergeRequestDto::class);
        if (!$validated->isValid || !$validated->dto instanceof RecordMergeRequestDto) {
            return $this->createJsonResponse(['error' => self::ERR_VALIDATION, 'errors' => $validated->errors], 422);
        }

        return $this->runRecordMerge($r, $moduleName, $moduleMeta, $gw, $validated->dto, $ctx);
    }

    private function runRecordMerge(
        ServerRequestInterface $r,
        string $moduleName,
        ModuleMetadata $moduleMeta,
        HtmxEngineExtendedActionGateway $gw,
        RecordMergeRequestDto $dto,
        PermissionContext $ctx,
    ): ResponseInterface {
        try {
            $result = $gw->createMergeService()->mergeRecords(
                $moduleName,
                $moduleMeta->tableName,
                $dto->resolvedMasterId(),
                $dto->resolvedMergedIds(),
                $ctx,
                $dto->resolvedFieldOverrides()
            );

            $response = $this->createJsonResponse(['status' => 'ok', 'data' => $result], 200)
                ->withHeader('HX-Trigger', (string) json_encode(['recordsMerged' => $result]));
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->parent->getFactory(), $e, $r);
        } catch (PermissionDeniedException $e) {
            error_log('[HtmxRecordMergeDispatcher] Record merge denied: ' . $e->getMessage());
            $response = $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
        } catch (InvalidArgumentException $e) {
            error_log('[HtmxRecordMergeDispatcher] Record merge invalid input: ' . $e->getMessage());
            $response = $this->createJsonResponse(['error' => 'Invalid merge request parameters.'], 422);
        }

        return $response;
    }

    private function handleLockToggle(
        ServerRequestInterface $r,
        string $moduleName,
        int $recordId,
        PermissionContext $ctx,
    ): ResponseInterface {
        if ($r->getMethod() !== 'POST' || !$ctx->isAuthenticated()) {
            return $r->getMethod() !== 'POST'
                ? $this->parent->getFactory()->createResponse(405)
                : $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
        }
        $gw = $this->parent->getEngineApi()->getExtendedActionGateway();
        $moduleMeta = $this->resolveModuleMetadata($moduleName);
        if (!$gw->isAvailable() || $moduleMeta === null) {
            return $this->createJsonResponse(['error' => 'Module unavailable'], 404);
        }

        return $this->executeLockToggle($r, $moduleName, $moduleMeta, $recordId, $gw, $ctx);
    }

    private function executeLockToggle(
        ServerRequestInterface $r,
        string $moduleName,
        ModuleMetadata $moduleMeta,
        int $recordId,
        HtmxEngineExtendedActionGateway $gw,
        PermissionContext $ctx,
    ): ResponseInterface {
        $validated = $this->validator->validateRequest($r, RecordLockToggleDto::class);
        if (!$validated->isValid || !$validated->dto instanceof RecordLockToggleDto) {
            return $this->createJsonResponse(['error' => self::ERR_VALIDATION, 'errors' => $validated->errors], 422);
        }

        try {
            $lockService = $gw->createLockService();
            $result = match ($validated->dto->resolvedMode()) {
                'lock'   => $lockService->lockRecord($moduleName, $moduleMeta->tableName, $recordId, $ctx),
                'unlock' => $lockService->unlockRecord($moduleName, $moduleMeta->tableName, $recordId, $ctx),
                default  => $lockService->toggleLock($moduleName, $moduleMeta->tableName, $recordId, $ctx),
            };
            $response = $this->createJsonResponse(['status' => 'ok', 'data' => $result], 200)
                ->withHeader('HX-Trigger', (string) json_encode(['recordLockChanged' => $result]));
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->parent->getFactory(), $e, $r);
        } catch (PermissionDeniedException $e) {
            error_log('[HtmxRecordMergeDispatcher] Record lock denied: ' . $e->getMessage());
            $response = $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
        }

        return $response;
    }

    private function handleTicketSplit(
        ServerRequestInterface $r,
        string $moduleName,
        int $ticketId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $method = $r->getMethod();
        if ($method !== 'GET' && $method !== 'POST') {
            return $this->parent->getFactory()->createResponse(405);
        }
        $resolved = $this->authorizeTicketSplit($moduleName, $ticketId, $ctx);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        [$gw, $moduleMeta] = $resolved;

        return $method === 'GET'
            ? $this->renderTicketSplitModal($r, $moduleName, $moduleMeta, $ticketId, $gw, $ctx)
            : $this->executeTicketSplit($r, $moduleName, $moduleMeta, $ticketId, $gw, $ctx);
    }

    /** @return ResponseInterface|array{0: HtmxEngineExtendedActionGateway, 1: ModuleMetadata} */
    private function authorizeTicketSplit(
        string $moduleName,
        int $ticketId,
        PermissionContext $ctx,
    ): ResponseInterface|array {
        $gw = $this->parent->getEngineApi()->getExtendedActionGateway();
        $guard = $gw->getGuard();
        $moduleMeta = $this->resolveModuleMetadata($moduleName);
        if (!$gw->isAvailable() || $moduleMeta === null) {
            return $this->createJsonResponse(['error' => 'Module unavailable'], 404);
        }
        $canModule = $ctx->isAuthenticated()
            && $guard->canView($ctx, $moduleName, $moduleName)
            && $guard->canAction($ctx, 'edit', $moduleName)
            && $guard->canAction($ctx, 'create', $moduleName);
        if (!$canModule) {
            return $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
        }
        $ticketRow = $gw->fetchAvailableRecord($moduleMeta->tableName, $ticketId, $ctx);

        return match (true) {
            $ticketRow === null => $this->createJsonResponse(['error' => 'Record not found'], 404),
            !$guard->canRecord($ctx, $ticketRow + ['module_name' => $moduleName], 'edit')
                => $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403),
            default => [$gw, $moduleMeta],
        };
    }

    private function renderTicketSplitModal(
        ServerRequestInterface $r,
        string $moduleName,
        ModuleMetadata $moduleMeta,
        int $ticketId,
        HtmxEngineExtendedActionGateway $gw,
        PermissionContext $ctx,
    ): ResponseInterface {
        $query = $r->getQueryParams();
        $emailId = isset($query['email_id']) ? (int) $query['email_id'] : 0;
        $commentId = isset($query['comment_id']) ? (int) $query['comment_id'] : 0;
        $preview = $gw->createTicketSplitService()
            ->buildSplitPreview($moduleMeta->tableName, $ticketId, $emailId, $commentId, $ctx, $moduleName);
        $twig = $this->parent->getTwig();
        $html = $twig !== null ? $twig->render('engine/modals/modal_ticket_split.twig', [
            'module_name' => $moduleName, 'ticket_id' => $ticketId,
            'email_id' => $emailId, 'comment_id' => $commentId, 'preview' => $preview,
        ]) : '';

        return $this->createHtmlResponse($html);
    }

    private function executeTicketSplit(
        ServerRequestInterface $r,
        string $moduleName,
        ModuleMetadata $moduleMeta,
        int $ticketId,
        HtmxEngineExtendedActionGateway $gw,
        PermissionContext $ctx,
    ): ResponseInterface {
        $validated = $this->validator->validateRequest($r, TicketSplitRequestDto::class);
        if (!$validated->isValid || !$validated->dto instanceof TicketSplitRequestDto) {
            return $this->createJsonResponse(['error' => self::ERR_VALIDATION, 'errors' => $validated->errors], 422);
        }

        return $this->runTicketSplit($r, $moduleName, $moduleMeta, $ticketId, $gw, $validated->dto, $ctx);
    }

    private function runTicketSplit(
        ServerRequestInterface $r,
        string $moduleName,
        ModuleMetadata $moduleMeta,
        int $ticketId,
        HtmxEngineExtendedActionGateway $gw,
        TicketSplitRequestDto $dto,
        PermissionContext $ctx,
    ): ResponseInterface {
        try {
            $result = $gw->createTicketSplitService()->splitTicket(
                $moduleName,
                $moduleMeta->tableName,
                $ticketId,
                $dto->toPayloadArray(),
                $ctx
            );
            $response = $this->createJsonResponse(['status' => 'ok', 'data' => $result], 201)
                ->withHeader('HX-Trigger', (string) json_encode(['ticketSplitCreated' => $result]));
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->parent->getFactory(), $e, $r);
        } catch (PermissionDeniedException $e) {
            error_log('[HtmxRecordMergeDispatcher] Ticket split denied: ' . $e->getMessage());
            $response = $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
        } catch (InvalidArgumentException $e) {
            error_log('[HtmxRecordMergeDispatcher] Ticket split invalid input: ' . $e->getMessage());
            $response = $this->createJsonResponse(['error' => 'Invalid ticket split parameters.'], 422);
        }

        return $response;
    }

    private function resolveModuleMetadata(string $moduleName): ?ModuleMetadata
    {
        try {
            return $this->parent->getEngineApi()->getCrudService()->getMetadataRepository()->findModule($moduleName);
        } catch (ModuleNotFoundException) {
            return null;
        }
    }

    /** @param array<string, mixed> $payload */
    private function createJsonResponse(array $payload, int $status): ResponseInterface
    {
        $res = $this->parent->getFactory()->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8');
        $res->getBody()->write((string) json_encode($payload));

        return $res;
    }

    private function createHtmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $res = $this->parent->getFactory()->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8');
        $res->getBody()->write($html);

        return $res;
    }
}
