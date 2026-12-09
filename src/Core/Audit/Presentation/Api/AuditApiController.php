<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Dto\BackfillGeoIpRequestDto;
use App\Core\Audit\Application\Dto\PruneAuditLogsRequestDto;
use App\Core\Audit\Application\Service\ActionAuditHashChainService;
use App\Core\Audit\Application\Service\AuditIntegrityService;
use App\Core\Audit\Application\Service\AuditRetentionService;
use App\Core\Audit\Domain\Repository\SecurityAuditRepositoryInterface;
use App\Core\Cron\Application\Task\BackfillTelemetryGeoIpTask;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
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
    private const string ACTIONS_TABLE = 'logs_audit_actions_records';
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

    private PermissionContextFactory $contextFactory;
    private RequestValidationService $validationService;

    /**
     * AuditApiController constructor.
     *
     * Fails closed (403) when `$permissionGuard` is not injected (zero bare `new PermissionGuard()`).
     */
    public function __construct(
        private ResponseFactoryInterface         $factory,
        private AuditIntegrityService            $integrityService,
        private SecurityAuditRepositoryInterface $securityRepo,
        private AuditRetentionService            $retentionService,
        ?PermissionContextFactory                $contextFactory = null,
        private ?PermissionGuard                 $permissionGuard = null,
        private ?ActionAuditHashChainService     $actionChainService = null,
        private ?BackfillTelemetryGeoIpTask      $geoBackfillTask = null,
        private ?PDO                             $pdo = null,
    ) {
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

        $params = $request->getQueryParams();
        $limit = max(1, min(100, (int) ($params['limit'] ?? 25)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $offset = ($page - 1) * $limit;
        $criteria = $this->extractSecurityEventCriteria($params);

        try {
            $events = $this->securityRepo->find($criteria, $limit, $offset);
            $total = $this->securityRepo->count($criteria);
            $data = array_map(static fn($e): array => $e->toArray(), $events);

            return $this->jsonSuccess($this->factory, [
                'records'     => $data,
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int) ceil($total / $limit),
            ]);
        } catch (\Exception $e) {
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
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (!$pdo instanceof PDO) {
            return $this->jsonError($this->factory, 'Database connection is unavailable.', 503);
        }
        $task = $this->geoBackfillTask ?? new BackfillTelemetryGeoIpTask($pdo);

        return $this->jsonSuccess($this->factory, $task->executeBackfill($pdo, $dto->tier, $dto->limit));
    }

    private function executeIntegrityVerification(?string $targetTable, PermissionContext $ctx): ResponseInterface
    {
        if ($targetTable === self::ACTIONS_TABLE && $this->actionChainService === null) {
            return $this->jsonError($this->factory, 'Action audit chain verifier is unavailable.', 503);
        }

        try {
            $crudTables = $this->resolveCrudTablesToVerify($targetTable);
            $reports = [];
            $overallValid = true;

            foreach ($crudTables as $table) {
                $res = $this->integrityService->verifyTableChain($table);
                $reports[$table] = $res->toArray();
                if (!$res->isValid) {
                    $overallValid = false;
                }
            }

            $checkActions = $this->actionChainService !== null
                && ($targetTable === null || $targetTable === self::ACTIONS_TABLE);
            if ($checkActions) {
                $tier = AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::panel();
                $actionReport = $this->actionChainService->verifyChainIntegrity($tier);
                $reports[self::ACTIONS_TABLE] = $actionReport;
                if ($actionReport['valid'] !== true) {
                    $overallValid = false;
                }
            }

            $verifiedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');

            return $this->jsonSuccess($this->factory, [
                'overall_valid' => $overallValid,
                'tables'        => $reports,
                'verified_at'   => $verifiedAt,
            ]);
        } catch (\Exception $e) {
            error_log('[AuditApiController] actionVerifyIntegrity error: ' . $e->getMessage());

            return $this->jsonError($this->factory, self::ERR_INTERNAL_AUDIT, 500);
        }
    }

    /** @return list<string> */
    private function resolveCrudTablesToVerify(?string $targetTable): array
    {
        if ($targetTable === self::ACTIONS_TABLE) {
            return [];
        }

        return $targetTable !== null ? [$targetTable] : AuditIntegrityService::ALLOWED_TABLES;
    }

    private function executePrune(PruneAuditLogsRequestDto $dto): ResponseInterface
    {
        try {
            $pruned = $this->retentionService->pruneExpiredLogs(
                $dto->auditRetentionDays,
                $dto->securityRetentionDays,
                $dto->authRetentionDays
            );

            return $this->jsonSuccess($this->factory, [
                'pruned'     => $pruned,
                'total'      => array_sum($pruned),
                'audit_days' => $dto->auditRetentionDays,
                'sec_days'   => $dto->securityRetentionDays,
                'auth_days'  => $dto->authRetentionDays,
            ]);
        } catch (\Exception $e) {
            error_log('[AuditApiController] actionPrune error: ' . $e->getMessage());

            return $this->jsonError($this->factory, self::ERR_INTERNAL_AUDIT, 500);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private function extractSecurityEventCriteria(array $params): array
    {
        $criteria = [];
        foreach (['event_type', 'severity', 'request_id'] as $key) {
            if (!empty($params[$key]) && is_scalar($params[$key])) {
                $criteria[$key] = (string) $params[$key];
            }
        }

        return $criteria;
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
