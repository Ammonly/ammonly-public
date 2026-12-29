<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Modules\Panel\Security\AccountLockouts\Application\DTO\AdminAccountUnlockRequestDto;
use App\Modules\Panel\Security\AccountLockouts\Application\DTO\BulkAccountUnlockRequestDto;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutApiApplicationService;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\InactiveAccountCannotBeUnlockedException;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\SecurityLockoutException;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\UnauthorizedUnlockException;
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
 * Exposes `/api/v1/security/lockouts` JSON endpoints with centralized validation,
 * multi-tier scope resolution, and fail-close CBAC enforcement.
 */
final readonly class AccountLockoutsApiController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'account_lockouts';
    private const string ERR_AUTH_REQUIRED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';

    private AccountLockoutApiApplicationService $lockoutService;

    /**
     * @param AccountLockoutApiApplicationService|object $lockoutRepository
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        object $lockoutRepository,
        ?AccountLockoutManager $lockoutManager,
        private CurrentUser $currentUser,
        private ?PermissionGuard $permissionGuard = null,
        private ?RequestValidationService $validator = null,
        ?Closure $tierScopeFactory = null,
    ) {
        $this->lockoutService = AccountLockoutApiApplicationService::fromControllerArgs(
            $lockoutRepository,
            $lockoutManager,
            $tierScopeFactory
        );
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
        $result = $this->lockoutService->listPaginated(
            $context,
            $this->extractQueryTier($request, null),
            $perPage,
            $offset,
            $status,
            $search
        );
        $total = $result['total'];
        $totalPages = (int) ceil($total / max(1, $perPage));

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'success' => true,
            'data'    => $result['data'],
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
        $rawTier = $this->extractQueryTier($request, $dto?->tier);
        $note = ($dto !== null && $dto->note !== null && trim($dto->note) !== '')
            ? trim($dto->note)
            : 'Unlocked via REST API';

        try {
            $lockout = $this->lockoutService->unlockSingle($id, $adminUserId, $note, $context, $guard, $rawTier);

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

        $rawTier = $this->extractQueryTier($request, $dto?->tier);
        $note = ($dto !== null && $dto->note !== null && trim($dto->note) !== '')
            ? trim($dto->note)
            : 'Bulk unlocked via REST API';
        $summary = $this->lockoutService->bulkUnlock($ids, $adminUserId, $note, $context, $guard, $rawTier);

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'success' => true,
            'message' => "Unlocked {$summary['unlocked_count']} account lockout(s).",
            'data'    => $summary,
        ], 200);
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

    private function extractQueryTier(?ServerRequestInterface $request, ?string $dtoTier): ?string
    {
        if ($dtoTier !== null && trim($dtoTier) !== '') {
            return $dtoTier;
        }
        $queryParams = $request?->getQueryParams() ?? [];

        return isset($queryParams['tier']) && is_string($queryParams['tier']) ? $queryParams['tier'] : null;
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
        int $actorUserId,
    ): ?PermissionContext {
        $rawContext = $request?->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        if ($rawContext instanceof PermissionContext && $rawContext->isAuthenticated()) {
            return $rawContext;
        }

        return $actorUserId > 0 ? PermissionContext::fromSession(['id' => $actorUserId], '127.0.0.1') : null;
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
