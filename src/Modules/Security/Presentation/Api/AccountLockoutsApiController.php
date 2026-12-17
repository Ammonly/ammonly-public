<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Security\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Security\Application\DTO\AdminAccountUnlockRequestDto;
use App\Modules\Security\Application\DTO\BulkAccountUnlockRequestDto;
use App\Modules\Security\Application\Service\AccountLockoutManager;
use App\Modules\Security\Domain\Exception\InactiveAccountCannotBeUnlockedException;
use App\Modules\Security\Domain\Exception\SecurityLockoutException;
use App\Modules\Security\Domain\Exception\UnauthorizedUnlockException;
use App\Modules\Security\Domain\Model\AccountLockout;
use App\Modules\Security\Domain\Repository\AccountLockoutRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Closure;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\User\CurrentUser;

/**
 * REST API Controller for Account Lockouts.
 *
 * Exposes /api/v1/security/lockouts JSON endpoints with centralized validation,
 * multi-tier scope resolution, and fail-close CBAC enforcement.
 */
final readonly class AccountLockoutsApiController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'account_lockouts';
    private const string ERR_AUTH_REQUIRED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';

    /**
     * @param (Closure(AppTier): array{
     *     0: AccountLockoutRepositoryInterface,
     *     1: AccountLockoutManager
     * })|null $tierScopeFactory
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private AccountLockoutRepositoryInterface $lockoutRepository,
        private AccountLockoutManager $lockoutManager,
        private CurrentUser $currentUser,
        private ?PermissionGuard $permissionGuard = null,
        private ?RequestValidationService $validator = null,
        private ?Closure $tierScopeFactory = null,
    ) {
    }

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $actorUserId = $this->resolveCurrentUserId($request);
        $context = $this->resolvePermissionContext($request, $actorUserId);
        if ($context === null) {
            return $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401);
        }

        if ($this->permissionGuard === null || !$this->permissionGuard->canView($context, self::MODULE_NAME)) {
            return $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }

        $params = $request->getQueryParams();
        [$page, $perPage, $offset] = $this->resolvePaginationBounds($params);
        $status = (string) ($params['status'] ?? '');
        $search = (string) ($params['search'] ?? '');
        [$scopedRepo] = $this->resolveScopedServices($request, $context, null);

        $records = $scopedRepo->findAll($perPage, $offset, $status, $search);
        $total = $scopedRepo->countAll($status, $search);
        $totalPages = (int) ceil($total / max(1, $perPage));

        $data = array_map(static fn (AccountLockout $l): array => [
            'id'                    => $l->getId(),
            'subject_type'          => $l->getSubjectType(),
            'subject_id'            => $l->getSubjectId(),
            'login_identifier'      => $l->getLoginIdentifier(),
            'lockout_type'          => $l->getLockoutType()->value,
            'status'                => $l->getStatus()->value,
            'failed_attempts_count' => $l->getFailedAttemptsCount(),
            'source_ips'            => $l->getSourceIps(),
            'locked_at'             => $l->getLockedAt()->format(DATE_ATOM),
            'locked_until'          => $l->getLockedUntil()?->format(DATE_ATOM),
            'is_active'             => $l->isCurrentlyActive(),
            'remaining_seconds'     => $l->getRemainingSeconds(),
        ], $records);

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'success' => true,
            'data'    => $data,
            'meta'    => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total_count' => $total,
                'total_pages' => $totalPages,
                'total'       => $total,
                'limit'       => $perPage,
                'offset'      => $offset,
            ],
        ], 200);
    }

    public function unlock(int $id, ?ServerRequestInterface $request = null): ResponseInterface
    {
        [$adminUserId, $context, $guard, $denied] = $this->authorizeUnlockAction($request, false);
        if ($denied !== null || $context === null || $guard === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }

        $dto = $this->parseAdminUnlockDto($request);
        [, $scopedManager] = $this->resolveScopedServices($request, $context, $dto?->tier);
        $note = ($dto !== null && $dto->note !== null && trim($dto->note) !== '')
            ? trim($dto->note)
            : 'Unlocked via REST API';

        try {
            $lockout = $scopedManager->unlockByAdmin(
                lockoutId:    $id,
                adminUserId:  $adminUserId,
                isAuthorized: true,
                note:         $note,
                context:      $context,
                guard:        $guard
            );

            $response = $this->buildJsonResponse($this->responseFactory, [
                'status'  => true,
                'success' => true,
                'message' => "Account lockout #{$id} unlocked successfully.",
                'data'    => [
                    'id'          => $lockout->getId(),
                    'status'      => $lockout->getStatus()->value,
                    'unlocked_at' => $lockout->getUnlockedAt()?->format(DATE_ATOM),
                ],
            ], 200);
        } catch (Exception $e) {
            $response = $this->handleUnlockException($e);
        }

        return $response;
    }

    public function bulkUnlock(ServerRequestInterface $request): ResponseInterface
    {
        [$adminUserId, $context, $guard, $denied] = $this->authorizeUnlockAction($request, true);
        if ($denied !== null || $context === null || $guard === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }

        $validator = $this->validator ?? new RequestValidationService();
        $validation = $validator->validateRequest($request, BulkAccountUnlockRequestDto::class);
        $dto = $validation->dto;
        $ids = $dto instanceof BulkAccountUnlockRequestDto ? $dto->getNormalizedIds() : [];
        if (!$validation->isValid || $ids === []) {
            return $this->jsonError($this->responseFactory, 'Select at least one valid lockout ID.', 422);
        }

        [$scopedRepo, $scopedManager] = $this->resolveScopedServices($request, $context, $dto?->tier);
        $note = ($dto !== null && $dto->note !== null && trim($dto->note) !== '')
            ? trim($dto->note)
            : 'Bulk unlocked via REST API';

        return $this->executeBulkUnlockBatch($ids, $adminUserId, $note, $context, $guard, $scopedRepo, $scopedManager);
    }

    /**
     * @return array{0: int, 1: ?PermissionContext, 2: ?PermissionGuard, 3: ?ResponseInterface}
     */
    private function authorizeUnlockAction(?ServerRequestInterface $request, bool $isBulk): array
    {
        $adminUserId = $this->resolveCurrentUserId($request);
        $context = $this->resolvePermissionContext($request, $adminUserId);
        if ($context === null || $adminUserId <= 0) {
            return [0, null, null, $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401)];
        }

        if ($this->permissionGuard === null || !$this->canUnlock($this->permissionGuard, $context, $isBulk)) {
            return [0, null, null, $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403)];
        }

        return [$adminUserId, $context, $this->permissionGuard, null];
    }

    /**
     * @param list<int> $ids
     */
    private function executeBulkUnlockBatch(
        array $ids,
        int $adminUserId,
        string $note,
        PermissionContext $context,
        PermissionGuard $guard,
        AccountLockoutRepositoryInterface $scopedRepo,
        AccountLockoutManager $scopedManager
    ): ResponseInterface {
        $unlockedIds = [];
        $skippedInactive = 0;
        $alreadyUnlocked = 0;
        $notFound = 0;

        foreach ($ids as $lockoutId) {
            $existing = $scopedRepo->findById($lockoutId);
            if ($existing === null) {
                $notFound++;
                continue;
            }
            if (!$existing->isCurrentlyActive()) {
                $alreadyUnlocked++;
                continue;
            }
            try {
                $scopedManager->unlockByAdmin(
                    lockoutId:    $lockoutId,
                    adminUserId:  $adminUserId,
                    isAuthorized: true,
                    note:         $note,
                    context:      $context,
                    guard:        $guard
                );
                $unlockedIds[] = $lockoutId;
            } catch (InactiveAccountCannotBeUnlockedException) {
                $skippedInactive++;
            }
        }

        $unlockedCount = count($unlockedIds);

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'success' => true,
            'message' => "Unlocked {$unlockedCount} account lockout(s).",
            'data'    => [
                'unlocked_count'         => $unlockedCount,
                'skipped_inactive_count' => $skippedInactive,
                'already_unlocked_count' => $alreadyUnlocked,
                'not_found_count'        => $notFound,
                'unlocked_ids'           => $unlockedIds,
            ],
        ], 200);
    }

    private function canUnlock(PermissionGuard $guard, PermissionContext $context, bool $isBulk): bool
    {
        if ($isBulk && $guard->canAction($context, 'bulk_unlock_lockouts', self::MODULE_NAME)) {
            return true;
        }

        return $guard->canAction($context, 'unlock_lockout', self::MODULE_NAME)
            || $guard->canAction($context, 'edit', self::MODULE_NAME)
            || $guard->canAction($context, 'unlock', 'security_lockouts')
            || $guard->canAction($context, 'unlock_account', null);
    }

    private function parseAdminUnlockDto(?ServerRequestInterface $request): ?AdminAccountUnlockRequestDto
    {
        if ($request === null) {
            return null;
        }
        $validator = $this->validator ?? new RequestValidationService();
        $result = $validator->validateRequest($request, AdminAccountUnlockRequestDto::class);

        return $result->isValid && $result->dto instanceof AdminAccountUnlockRequestDto ? $result->dto : null;
    }

    /**
     * @return array{0: AccountLockoutRepositoryInterface, 1: AccountLockoutManager}
     */
    private function resolveScopedServices(
        ?ServerRequestInterface $request,
        PermissionContext $context,
        ?string $dtoTier
    ): array {
        if ($this->tierScopeFactory === null || $context->actorTierId !== AppTier::panel()->tierId()) {
            return [$this->lockoutRepository, $this->lockoutManager];
        }

        $queryParams = $request?->getQueryParams() ?? [];
        $queryTier = isset($queryParams['tier']) && is_string($queryParams['tier']) ? $queryParams['tier'] : '';
        $rawTier = $dtoTier ?? $queryTier;
        $targetTier = $rawTier !== '' ? AppTier::tryFromProfile(trim($rawTier)) : null;
        if ($targetTier === null) {
            return [$this->lockoutRepository, $this->lockoutManager];
        }

        return ($this->tierScopeFactory)($targetTier);
    }

    private function handleUnlockException(Exception $e): ResponseInterface
    {
        $status = match (true) {
            $e instanceof InactiveAccountCannotBeUnlockedException => 422,
            $e instanceof UnauthorizedUnlockException => 403,
            $e instanceof SecurityLockoutException && $e->getCode() === 404 => 404,
            default => 500,
        };

        if ($status === 500) {
            error_log('[AccountLockoutsApiController] unlock failed: ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Internal server error while unlocking account.', 500);
        }

        return $this->jsonError($this->responseFactory, $e->getMessage(), $status);
    }

    private function resolvePermissionContext(
        ?ServerRequestInterface $request,
        int $actorUserId
    ): ?PermissionContext {
        $rawContext = $request?->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        if ($rawContext instanceof PermissionContext && $rawContext->isAuthenticated()) {
            return $rawContext;
        }

        if ($actorUserId <= 0) {
            return null;
        }

        return PermissionContext::fromSession(['id' => $actorUserId], '127.0.0.1');
    }

    private function resolveCurrentUserId(?ServerRequestInterface $request = null): int
    {
        $rawContext = $request?->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        if ($rawContext instanceof PermissionContext && $rawContext->actorUserId > 0) {
            return $rawContext->actorUserId;
        }

        $attrUserId = $request?->getAttribute('user_id');
        if (is_numeric($attrUserId) && (int) $attrUserId > 0) {
            return (int) $attrUserId;
        }

        $sessionId = !$this->currentUser->isGuest() ? $this->currentUser->getId() : null;

        return (is_numeric($sessionId) && (int) $sessionId > 0) ? (int) $sessionId : 0;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: int, 1: int, 2: int}
     */
    private function resolvePaginationBounds(array $params): array
    {
        $hasPerPage = isset($params['per_page']) && $params['per_page'] !== '';
        $hasLimit = isset($params['limit']) && $params['limit'] !== '';
        $hasPage = isset($params['page']) && $params['page'] !== '';
        $defaultSize = ($hasPerPage || $hasPage) ? 25 : 20;
        $fallbackSize = $hasLimit ? $params['limit'] : $defaultSize;
        $rawSize = $hasPerPage ? $params['per_page'] : $fallbackSize;
        $perPage = min(100, max(1, (int) $rawSize));

        if ($hasPage) {
            $page = max(1, min(10000, (int) $params['page']));
            $offset = ($page - 1) * $perPage;
        } else {
            $offset = max(0, min(100000, (int) ($params['offset'] ?? 0)));
            $page = intdiv($offset, $perPage) + 1;
        }

        return [$page, $perPage, $offset];
    }
}
