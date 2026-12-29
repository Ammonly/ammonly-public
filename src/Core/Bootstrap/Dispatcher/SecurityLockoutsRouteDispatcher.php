<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Middleware\ApiTokenMiddleware;
use App\Core\Bootstrap\Dispatcher\Handler\AuthProtectedRequestHandler;
use App\Core\Bootstrap\Dto\RequestUnlockRequestDto;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\WebRouteRateLimiter;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountUnlockService;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Api\AccountLockoutsApiController;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Htmx\AccountLockoutsHtmxController;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Web\AccountLockoutsWebController;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Web\AccountSelfUnlockController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Closure;
use DomainException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Route Dispatcher for Security Account Lockouts and Self-Service Unlock endpoints.
 */
final readonly class SecurityLockoutsRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string API_LOCKOUTS_PATH = '/api/v1/security/lockouts';
    private const string MIME_JSON = 'application/json';

    private AccountSelfUnlockController $selfUnlockController;
    private RequestValidationService $validationService;

    public function __construct(
        private AccountLockoutsWebController $webController,
        private AccountLockoutsHtmxController $htmxController,
        private AccountLockoutsApiController $apiController,
        private AccountUnlockService $unlockService,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private CsrfMiddleware $csrfMiddleware,
        private Psr17Factory $psr17Factory,
        private ?PermissionContextFactory $contextFactory = null,
        ?AccountSelfUnlockController $selfUnlockController = null,
        private ?ApiTokenMiddleware $apiTokenMiddleware = null,
        ?RequestValidationService $validationService = null
    ) {
        $this->selfUnlockController = $selfUnlockController
            ?? new AccountSelfUnlockController($this->psr17Factory, $this->unlockService);
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    public function canDispatch(string $path): bool
    {
        return $this->isAdminLockoutsRoute($path)
            || $path === '/auth/request-unlock'
            || $path === '/unlock-account';
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $isApiRoute = str_starts_with($path, self::API_LOCKOUTS_PATH);
        $tier = $this->resolveActiveTier($request);
        if (
            $this->isAdminLockoutsRoute($path)
            && !\App\Core\Tier\Application\Policy\TierAccessPolicy::canManageSystemMetadata($tier)
        ) {
            return $isApiRoute
                ? $this->jsonForbiddenResponse('Access denied: Panel tier required.')
                : $this->psr17Factory->createResponse(403);
        }

        return match (true) {
            $path === '/htmx/security/lockouts/list' =>
                $this->dispatchHtmxList($request),
            (bool) preg_match('#^/htmx/security/lockouts/(\d+)/unlock$#', $path, $m) =>
                $this->dispatchHtmxUnlock((int) $m[1], $request),
            $path === self::API_LOCKOUTS_PATH =>
                $this->dispatchApiList($request),
            $path === '/api/v1/security/lockouts/bulk-unlock' =>
                $this->dispatchApiBulkUnlock($request),
            (bool) preg_match('#^/api/v1/security/lockouts/(\d+)/unlock$#', $path, $m) =>
                $this->dispatchApiUnlock((int) $m[1], $request),
            $path === '/auth/request-unlock' =>
                $this->dispatchRequestUnlock($request),
            $path === '/unlock-account' =>
                $this->dispatchUnlockAccount($request),
            default => null,
        };
    }

    private function isAdminLockoutsRoute(string $path): bool
    {
        return str_starts_with($path, '/htmx/security/lockouts')
            || str_starts_with($path, self::API_LOCKOUTS_PATH);
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        return ActiveTierRequestResolver::resolve($request);
    }

    private function hasAuthenticatedRequestIdentity(ServerRequestInterface $request): bool
    {
        $authType = $request->getAttribute('auth_type');
        $tokenUserId = $request->getAttribute('user_id');
        if ($authType === 'token' && is_numeric($tokenUserId) && (int) $tokenUserId > 0) {
            return true;
        }

        $context = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);

        return $context instanceof PermissionContext && $context->isAuthenticated();
    }

    public function getWebController(): AccountLockoutsWebController
    {
        return $this->webController;
    }

    public function enrichContext(ServerRequestInterface $request): ServerRequestInterface
    {
        if ($this->contextFactory === null) {
            return $request;
        }
        $existing = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        if ($existing instanceof PermissionContext && $existing->isAuthenticated()) {
            return $request;
        }

        return $request->withAttribute(
            PermissionContextMiddleware::REQUEST_ATTRIBUTE,
            $this->contextFactory->createFromRequest($request)
        );
    }

    private function dispatchHtmxList(ServerRequestInterface $request): ResponseInterface
    {
        return $this->authMiddleware->process(
            $request,
            $this->closureHandler(
                fn(ServerRequestInterface $req): ResponseInterface => $this->htmxController->listPartial(
                    $this->enrichContext($req)
                )
            )
        );
    }

    private function dispatchHtmxUnlock(int $id, ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        $innerHandler = $this->closureHandler(
            fn(ServerRequestInterface $req): ResponseInterface => $this->htmxController->unlockPartial(
                $id,
                $this->enrichContext($req)
            )
        );
        $authProtected = new AuthProtectedRequestHandler($this->authMiddleware, $innerHandler);

        return $this->csrfMiddleware->process($request, $authProtected);
    }

    private function dispatchApiList(ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'GET') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'GET');
        }

        return $this->dispatchAuthenticatedPanelApi(
            $request,
            false,
            fn(ServerRequestInterface $req): ResponseInterface => $this->apiController->list($req)
        );
    }

    private function dispatchApiBulkUnlock(ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        return $this->dispatchAuthenticatedPanelApi(
            $request,
            true,
            fn(ServerRequestInterface $req): ResponseInterface => $this->apiController->bulkUnlock($req)
        );
    }

    private function dispatchApiUnlock(int $id, ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        return $this->dispatchAuthenticatedPanelApi(
            $request,
            true,
            fn(ServerRequestInterface $req): ResponseInterface => $this->apiController->unlock($id, $req)
        );
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $action */
    private function dispatchAuthenticatedPanelApi(
        ServerRequestInterface $request,
        bool $requireCsrfWhenSession,
        Closure $action
    ): ResponseInterface {
        $apiRequest = $request->withHeader('Accept', self::MIME_JSON);
        $panelCheckedHandler = $this->closureHandler(
            function (ServerRequestInterface $req) use ($action): ResponseInterface {
                $enriched = $this->enrichContext($req);
                return !$this->isPanelActor($enriched)
                    ? $this->jsonForbiddenResponse('Access denied: Panel tier identity required.')
                    : $action($enriched);
            }
        );

        if ($this->hasBearerOrApiKeyHeader($apiRequest) && $this->apiTokenMiddleware !== null) {
            return $this->apiTokenMiddleware->process($apiRequest, $panelCheckedHandler);
        }

        $targetHandler = $this->hasAuthenticatedRequestIdentity($apiRequest)
            ? $panelCheckedHandler
            : new AuthProtectedRequestHandler($this->authMiddleware, $panelCheckedHandler);

        return ($requireCsrfWhenSession && $apiRequest->getAttribute('auth_type') !== 'token')
            ? $this->csrfMiddleware->process($apiRequest, $targetHandler)
            : $targetHandler->handle($apiRequest);
    }

    private function hasBearerOrApiKeyHeader(ServerRequestInterface $request): bool
    {
        return str_starts_with($request->getHeaderLine('Authorization'), 'Bearer ')
            || $request->getHeaderLine('X-API-Key') !== '';
    }

    private function isPanelActor(ServerRequestInterface $request): bool
    {
        $actorTierId = $request->getAttribute('actor_tier_id');
        if (is_numeric($actorTierId) && (int) $actorTierId !== AppTier::panel()->tierId()) {
            return false;
        }
        $ctx = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);

        return $ctx instanceof PermissionContext
            && $ctx->isAuthenticated()
            && $ctx->actorTierId === AppTier::panel()->tierId();
    }

    private function dispatchRequestUnlock(ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        $throttled = WebRouteRateLimiter::checkOrReject($request, $this->psr17Factory, 'web_auth_request_unlock', 5);
        if ($throttled !== null) {
            return $throttled;
        }

        return $this->csrfMiddleware->process(
            $request,
            $this->closureHandler(
                fn(ServerRequestInterface $req): ResponseInterface => $this->handleRequestUnlock($req)
            )
        );
    }

    public function handleRequestUnlock(ServerRequestInterface $request): ResponseInterface
    {
        $validated = $this->validationService->validateRequest($request, RequestUnlockRequestDto::class);
        if (!$validated->isValid || !$validated->dto instanceof RequestUnlockRequestDto) {
            return $this->htmlResponse(
                '<div class="alert alert-danger py-2 small">Login identifier cannot be empty.</div>',
                400
            );
        }

        $genericMsg = '<div class="alert alert-success py-2 small shadow-sm">'
            . '<i class="bi bi-check-circle-fill me-1"></i> '
            . 'If the account exists and is eligible, an unlock link has been dispatched to your email.</div>';

        try {
            $this->unlockService->requestUnlockToken(trim($validated->dto->login));
        } catch (DomainException | RuntimeException) {
            return $this->htmlResponse($genericMsg, 200);
        }

        return $this->htmlResponse($genericMsg, 200);
    }

    private function dispatchUnlockAccount(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if ($method !== 'GET' && $method !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'GET, POST');
        }

        $throttled = WebRouteRateLimiter::checkOrReject(
            $request, $this->psr17Factory, 'web_auth_unlock_account', 10, 900
        );
        if ($throttled !== null) {
            return $throttled;
        }

        return $method === 'GET'
            ? $this->selfUnlockController->confirmForm($request)
            : $this->csrfMiddleware->process($request, $this->closureHandler(
                fn(ServerRequestInterface $req): ResponseInterface => $this->selfUnlockController->submitUnlock($req)
            ));
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $fn */
    private function closureHandler(Closure $fn): RequestHandlerInterface
    {
        return new class ($fn) implements RequestHandlerInterface {
            public function __construct(private Closure $fn)
            {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return ($this->fn)($req);
            }
        };
    }

    private function jsonForbiddenResponse(string $message): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse(403)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8');
        $json = (string) json_encode(['success' => false, 'error' => $message], JSON_THROW_ON_ERROR);
        $response->getBody()->write($json);

        return $response;
    }

    private function htmlResponse(string $html, int $status): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }
}
