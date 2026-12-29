<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Dto\BackfillGeoIpRequestDto;
use App\Core\Audit\Application\Dto\PruneAuditLogsRequestDto;
use App\Core\Audit\Application\Service\ActionAuditHashChainService;
use App\Core\Audit\Application\Service\AuditAdministrationApiService;
use App\Core\Audit\Application\Service\AuditIntegrityService;
use App\Core\Audit\Application\Service\AuditRetentionService;
use App\Core\Cron\Application\Task\BackfillTelemetryGeoIpTask;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Audit Management and Verification REST API Controller.
 *
 * Exposes endpoints for cryptographic integrity checks (NIST AU-9), security event inspection,
 * and automated log retention administration (NIST AU-4).
 *
 * @package App\Core\Audit\Presentation\Api
 */
final readonly class AuditApiController
{
    use ApiResponseTrait;

    private const string ERR_INTERNAL_AUDIT = 'Internal audit service error.';
    private const string TOOL_SYSTEM_AUDIT = 'system_audit';
    private const string ACTIONS_TABLE = AuditAdministrationApiService::ACTIONS_TABLE;
    private const string MODE_VIEW = 'view';
    private const string MODE_PRUNE = 'prune';
    private const string MODE_BACKFILL_GEO = 'backfill_geo';

    /** @var list<string> Strict allowlist of unprefixed audit tables exposed to the integrity API. */
    public const array ALLOWED_INTEGRITY_TABLES = [
        'logs_audit_create_records',
        'logs_audit_update_records',
        'logs_audit_delete_records',
        self::ACTIONS_TABLE,
    ];

    private AuditAdministrationApiService $auditService;
    private PermissionContextFactory $contextFactory;
    private RequestValidationService $validationService;

    /**
     * AuditApiController constructor.
     *
     * Fails closed (403) when `$permissionGuard` is not injected (zero bare `new PermissionGuard()`).
     */
    public function __construct(
        private ResponseFactoryInterface $factory,
        AuditIntegrityService $integrityService,
        object $securityRepo,
        AuditRetentionService $retentionService,
        ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        ?ActionAuditHashChainService $actionChainService = null,
        ?BackfillTelemetryGeoIpTask $geoBackfillTask = null,
        ?object $pdo = null,
    ) {
        $this->auditService = AuditAdministrationApiService::fromComponents(
            $integrityService,
            $securityRepo,
            $retentionService,
            $actionChainService,
            $geoBackfillTask,
            $pdo,
        );
        $this->contextFactory = $contextFactory ?? new PermissionContextFactory();
        $this->validationService = new RequestValidationService();
    }

    /**
     * Handles GET /api/v1/audit/integrity for cryptographic chain verification.
     */
    public function actionVerifyIntegrity(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, $authError] = $this->authenticateAndAuthorize($request, self::MODE_VIEW);
        if ($authError !== null) {
            return $authError;
        }

        $targetTable = $request->getQueryParams()['table'] ?? null;
        if ($targetTable !== null && $targetTable !== '') {
            if (!is_string($targetTable) || !in_array($targetTable, self::ALLOWED_INTEGRITY_TABLES, true)) {
                return $this->jsonError($this->factory, 'Invalid audit table parameter.', 422);
            }
        } else {
            $targetTable = null;
        }

        return $this->executeIntegrityVerification($targetTable, $ctx);
    }

    /**
     * Handles GET /api/v1/audit/security-events for incident log inspection.
     */
    public function actionListSecurityEvents(ServerRequestInterface $request): ResponseInterface
    {
        [, $authError] = $this->authenticateAndAuthorize($request, self::MODE_VIEW);
        if ($authError !== null) {
            return $authError;
        }

        try {
            return $this->jsonSuccess(
                $this->factory,
                $this->auditService->listSecurityEvents($request->getQueryParams())
            );
        } catch (Exception $e) {
            error_log('[AuditApiController] actionListSecurityEvents error: ' . $e->getMessage());

            return $this->jsonError($this->factory, self::ERR_INTERNAL_AUDIT, 500);
        }
    }

    /**
     * Handles POST /api/v1/audit/prune for manual/scheduled log pruning.
     */
    public function actionPrune(ServerRequestInterface $request): ResponseInterface
    {
        [, $authError] = $this->authenticateAndAuthorize($request, self::MODE_PRUNE);
        if ($authError !== null) {
            return $authError;
        }

        $validated = $this->validationService->validateRequest($request, PruneAuditLogsRequestDto::class);
        if (!$validated->isValid || !$validated->dto instanceof PruneAuditLogsRequestDto) {
            return $this->jsonError($this->factory, 'Validation failed.', 422, $validated->getErrors());
        }

        return $this->executePrune($validated->dto);
    }

    /**
     * Handles POST /api/v1/system/telemetry/backfill-geoip for retroactive IP country resolution.
     */
    public function actionBackfillGeoIp(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, $authError] = $this->authenticateAndAuthorize($request, self::MODE_BACKFILL_GEO);
        if ($authError !== null) {
            return $authError;
        }

        $validated = $this->validationService->validateRequest($request, BackfillGeoIpRequestDto::class);
        if (!$validated->isValid || !$validated->dto instanceof BackfillGeoIpRequestDto) {
            return $this->jsonError($this->factory, 'Validation failed.', 422, $validated->getErrors());
        }

        return $this->executeGeoIpBackfill($validated->dto, $ctx);
    }

    private function executeIntegrityVerification(?string $targetTable, PermissionContext $ctx): ResponseInterface
    {
        if ($targetTable === self::ACTIONS_TABLE && !$this->auditService->hasActionChainVerifier()) {
            return $this->jsonError($this->factory, 'Action audit chain verifier is unavailable.', 503);
        }

        try {
            return $this->jsonSuccess($this->factory, $this->auditService->verifyIntegrity($targetTable, $ctx));
        } catch (Exception $e) {
            error_log('[AuditApiController] actionVerifyIntegrity error: ' . $e->getMessage());

            return $this->jsonError($this->factory, self::ERR_INTERNAL_AUDIT, 500);
        }
    }

    private function executePrune(PruneAuditLogsRequestDto $dto): ResponseInterface
    {
        try {
            return $this->jsonSuccess($this->factory, $this->auditService->pruneLogs($dto));
        } catch (Exception $e) {
            error_log('[AuditApiController] actionPrune error: ' . $e->getMessage());

            return $this->jsonError($this->factory, self::ERR_INTERNAL_AUDIT, 500);
        }
    }

    private function executeGeoIpBackfill(BackfillGeoIpRequestDto $dto, PermissionContext $ctx): ResponseInterface
    {
        $actorTier = AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::panel();
        if ($actorTier !== AppTier::panel() && $dto->tier !== $actorTier->value) {
            return $this->jsonError(
                $this->factory,
                'Cross-tier GeoIP backfill requires Panel control-plane authority.',
                403
            );
        }

        $summary = $this->auditService->backfillGeoIp($dto);
        if ($summary === null) {
            return $this->jsonError($this->factory, 'Database connection is unavailable.', 503);
        }

        return $this->jsonSuccess($this->factory, $summary);
    }

    /**
     * Enforces explicit 401 authentication followed by fail-closed CBAC authorization (403).
     *
     * @return array{0: PermissionContext, 1: ResponseInterface|null}
     */
    private function authenticateAndAuthorize(ServerRequestInterface $request, string $mode): array
    {
        $ctx = $this->contextFactory->createFromRequest($request);
        if (!$ctx->isAuthenticated()) {
            return [$ctx, $this->jsonError($this->factory, 'Authentication required.', 401)];
        }

        $permitted = $this->hasRequiredCapability($ctx, $mode);
        $denyMsg = $mode === self::MODE_PRUNE ? 'Access denied to prune audit logs.' : 'Access denied.';
        $error = $permitted ? null : $this->jsonError($this->factory, $denyMsg, 403);

        return [$ctx, $error];
    }

    private function hasRequiredCapability(PermissionContext $ctx, string $mode): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return match ($mode) {
            self::MODE_PRUNE, self::MODE_BACKFILL_GEO => $this->permissionGuard->canAction(
                $ctx,
                self::MODE_PRUNE,
                'audit'
            ) || $this->permissionGuard->canTool($ctx, self::TOOL_SYSTEM_AUDIT),
            default => $this->permissionGuard->canView($ctx, 'system.audit_log')
                || $this->permissionGuard->canTool($ctx, self::TOOL_SYSTEM_AUDIT),
        };
    }
}
