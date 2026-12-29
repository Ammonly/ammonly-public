<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\HtmxEngineExtendedActionGateway;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Web\Dto\SyncToggleRequestDto;
use App\Core\Sync\Application\Service\RecordSyncAuditService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatches HTMX requests for Record Synchronization Audit and Sync Flag Toggling
 * with strict DTO validation, CBAC, and BOLA verification on both source and overridden target records.
 *
 * @package App\Core\Engine\Presentation\Web
 */
final readonly class HtmxRecordSyncAuditDispatcher
{
    private const string ERR_FORBIDDEN = 'Forbidden';
    private const string TEMPLATE_SYNC_AUDIT_TAB = 'engine/partials/record_sync_audit_tab.twig';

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
        if (preg_match('#^/htmx/engine/([a-z0-9_]+)/(\d+)/sync-audit$#', $path, $m)) {
            return $this->handleSyncAudit($r, $m[1], (int) $m[2], $ctx);
        }
        if (preg_match('#^/htmx/engine/([a-z0-9_]+)/(\d+)/sync-toggle$#', $path, $m)) {
            return $this->handleSyncToggle($r, $m[1], (int) $m[2], $ctx);
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function fetchAvailableRecord(
        HtmxEngineExtendedActionGateway $gateway,
        string $tableName,
        int $recordId,
        PermissionContext $ctx,
    ): ?array {
        return $gateway->fetchAvailableRecord($tableName, $recordId, $ctx);
    }

    private function handleSyncAudit(
        ServerRequestInterface $r,
        string $moduleName,
        int $recordId,
        PermissionContext $ctx,
    ): ResponseInterface {
        if ($r->getMethod() !== 'GET') {
            return $this->parent->getFactory()->createResponse(405);
        }
        $gw = $this->parent->getEngineApi()->getExtendedActionGateway();
        if (!$gw->isAvailable()) {
            return $this->createJsonResponse(['error' => 'Database unavailable'], 503);
        }
        $authErr = $this->authorizeModuleRecord($gw, $gw->getGuard(), $ctx, $moduleName, $recordId, 'read');

        return $authErr ?? $this->renderSyncAuditTab($gw->createSyncAuditService(), $ctx, $moduleName, $recordId);
    }

    private function handleSyncToggle(
        ServerRequestInterface $r,
        string $moduleName,
        int $recordId,
        PermissionContext $ctx,
    ): ResponseInterface {
        if ($r->getMethod() !== 'POST') {
            return $this->parent->getFactory()->createResponse(405);
        }
        $gw = $this->parent->getEngineApi()->getExtendedActionGateway();
        if (!$gw->isAvailable()) {
            return $this->createJsonResponse(['error' => 'Database unavailable'], 503);
        }

        return $this->executeSyncToggle($r, $gw, $moduleName, $recordId, $ctx);
    }

    private function executeSyncToggle(
        ServerRequestInterface $r,
        HtmxEngineExtendedActionGateway $gw,
        string $moduleName,
        int $recordId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $guard = $gw->getGuard();
        $authErr = $this->authorizeModuleRecord($gw, $guard, $ctx, $moduleName, $recordId, 'edit');
        if ($authErr !== null) {
            return $authErr;
        }

        $validated = $this->validator->validateRequest($r, SyncToggleRequestDto::class);
        if (!$validated->isValid || !$validated->dto instanceof SyncToggleRequestDto) {
            return $this->createJsonResponse(['error' => 'Validation failed', 'errors' => $validated->errors], 422);
        }

        return $this->applySyncToggle($gw, $guard, $ctx, $moduleName, $recordId, $validated->dto);
    }

    private function applySyncToggle(
        HtmxEngineExtendedActionGateway $gw,
        PermissionGuard $guard,
        PermissionContext $ctx,
        string $moduleName,
        int $recordId,
        SyncToggleRequestDto $dto,
    ): ResponseInterface {
        $targetModule = $dto->resolveTargetModule($moduleName);
        $targetRecordId = $dto->resolveTargetRecordId($recordId);

        if ($targetModule !== $moduleName || $targetRecordId !== $recordId) {
            $targetErr = $this->authorizeSyncTarget($gw, $guard, $ctx, $targetModule, $targetRecordId);
            if ($targetErr !== null) {
                return $targetErr;
            }
        }

        $auditService = $gw->createSyncAuditService();
        $auditService->toggleSyncFlag(
            $this->resolveSyncTierKey($ctx),
            $targetModule,
            $targetRecordId,
            $dto->resolveEnable()
        );

        return $this->renderSyncAuditTab($auditService, $ctx, $moduleName, $recordId);
    }

    private function authorizeModuleRecord(
        HtmxEngineExtendedActionGateway $gw,
        PermissionGuard $guard,
        PermissionContext $ctx,
        string $moduleName,
        int $recordId,
        string $operation,
    ): ?ResponseInterface {
        $canModule = $ctx->isAuthenticated()
            && $guard->canView($ctx, $moduleName, $moduleName)
            && ($operation !== 'edit' || $guard->canAction($ctx, 'edit', $moduleName));
        if (!$canModule) {
            return $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
        }
        $meta = $this->resolveModuleMetadata($moduleName);
        $row = $meta !== null ? $gw->fetchAvailableRecord($meta->tableName, $recordId, $ctx) : null;
        if ($meta === null || $row === null) {
            return $this->createJsonResponse(
                ['error' => $meta === null ? 'Module not found' : 'Record not found'],
                404
            );
        }

        return $guard->canRecord($ctx, $row + ['module_name' => $moduleName], $operation)
            ? null
            : $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
    }

    private function renderSyncAuditTab(
        RecordSyncAuditService $auditService,
        PermissionContext $ctx,
        string $moduleName,
        int $recordId,
    ): ResponseInterface {
        $viewModel = $auditService->buildSyncAuditViewModel($this->resolveSyncTierKey($ctx), $moduleName, $recordId);
        $twig = $this->parent->getTwig();
        $html = $twig !== null ? $twig->render(self::TEMPLATE_SYNC_AUDIT_TAB, $viewModel) : '';

        return $this->createHtmlResponse($html);
    }

    private function authorizeSyncTarget(
        HtmxEngineExtendedActionGateway $gw,
        PermissionGuard $guard,
        PermissionContext $ctx,
        string $targetModule,
        int $targetRecordId,
    ): ?ResponseInterface {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($targetModule, $ctx);
        } catch (PermissionDeniedException $e) {
            error_log('[HtmxRecordSyncAuditDispatcher] Cross-tier sync target denied: ' . $e->getMessage());

            return $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
        }

        if (!$guard->canView($ctx, $targetModule, $targetModule) || !$guard->canAction($ctx, 'edit', $targetModule)) {
            return $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
        }

        return $this->authorizeTargetRecordRow($gw, $guard, $ctx, $targetModule, $targetRecordId);
    }

    private function authorizeTargetRecordRow(
        HtmxEngineExtendedActionGateway $gw,
        PermissionGuard $guard,
        PermissionContext $ctx,
        string $targetModule,
        int $targetRecordId,
    ): ?ResponseInterface {
        $targetMeta = $targetRecordId > 0 ? $this->resolveModuleMetadata($targetModule) : null;
        $targetRow = $targetMeta !== null
            ? $gw->fetchAvailableRecord($targetMeta->tableName, $targetRecordId, $ctx)
            : null;
        if ($targetRow === null) {
            return $this->createJsonResponse(['error' => 'Target record not found'], 404);
        }

        return $guard->canRecord($ctx, $targetRow + ['module_name' => $targetModule], 'edit')
            ? null
            : $this->createJsonResponse(['error' => self::ERR_FORBIDDEN], 403);
    }

    private function resolveSyncTierKey(PermissionContext $ctx): string
    {
        $fromActor = \App\Core\Tier\Domain\Model\AppTier::tryFromTierId($ctx->actorTierId);
        if ($fromActor !== null && !$fromActor->isControlPlane()) {
            return $fromActor->value;
        }
        $tier = (new TierPrefixResolver())->resolveTier();

        return !$tier->isControlPlane() ? $tier->value : 'workspace';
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
