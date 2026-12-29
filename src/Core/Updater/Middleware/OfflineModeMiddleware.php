<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Service\OfflineHtmlRenderer;
use App\Core\Updater\Service\OfflineModeService;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment as TwigEnvironment;

/**
 * PSR-15 post-authentication middleware enforcing Joomla-style per-tier Offline Mode (`HTTP 503`)
 * while permitting positive `PermissionGuard` operators (on staff tiers) and cryptographically
 * signed Control Plane preview tokens (`ammonly_offline_preview`) to inspect live pages.
 *
 * @package App\Core\Updater\Middleware
 */
final readonly class OfflineModeMiddleware implements MiddlewareInterface
{
    public const string PREVIEW_COOKIE_NAME = 'ammonly_offline_preview';
    public const string PREVIEW_HEADER_NAME = 'X-Ammonly-Offline-Preview';
    private const string BYPASS_HEADER_NAME = 'X-Ammonly-Offline-Bypass';

    public function __construct(
        private OfflineModeService $offlineService,
        private ResponseFactoryInterface $responseFactory,
        private AppTier $activeTier,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?TwigEnvironment $twig = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $state = $request->getAttribute(MaintenanceModeMiddleware::SELF_TEST_ATTRIBUTE) === true
            ? ['is_offline' => false]
            : $this->offlineService->getStatus($this->activeTier);
        if (($state['is_offline'] ?? false) !== true || $this->isExemptControlOrAuthPath($request)) {
            return $handler->handle($request);
        }

        $bypassResult = $this->evaluateBypass($request);

        return $bypassResult['allowed']
            ? $this->forwardWithBypassBanner($request, $handler, $bypassResult)
            : $this->buildOfflineResponse($request, $state);
    }

    /**
     * @return array{allowed: bool, mode: string, setCookieToken: ?string}
     */
    private function evaluateBypass(ServerRequestInterface $request): array
    {
        $queryParams = $request->getQueryParams();
        $rawQueryToken = $queryParams[self::PREVIEW_COOKIE_NAME] ?? null;
        $queryToken = is_string($rawQueryToken) ? trim($rawQueryToken) : '';
        if ($queryToken !== '' && $this->offlineService->verifyPreviewToken($this->activeTier, $queryToken)) {
            return ['allowed' => true, 'mode' => 'preview_token', 'setCookieToken' => $queryToken];
        }

        $cookies = $request->getCookieParams();
        $cookieToken = isset($cookies[self::PREVIEW_COOKIE_NAME]) && is_string($cookies[self::PREVIEW_COOKIE_NAME])
            ? trim($cookies[self::PREVIEW_COOKIE_NAME])
            : trim($request->getHeaderLine(self::PREVIEW_HEADER_NAME));
        if ($cookieToken !== '' && $this->offlineService->verifyPreviewToken($this->activeTier, $cookieToken)) {
            return ['allowed' => true, 'mode' => 'preview_token', 'setCookieToken' => null];
        }

        $hasCapability = $this->hasPositiveStaffBypassCapability($request);

        return [
            'allowed'        => $hasCapability,
            'mode'           => $hasCapability ? 'capability' : '',
            'setCookieToken' => null,
        ];
    }

    private function hasPositiveStaffBypassCapability(ServerRequestInterface $request): bool
    {
        if ($this->activeTier->descriptor()->exposesGuestPlane() || $this->permissionGuard === null) {
            return false;
        }

        $ctxAttr = $request->getAttribute('permission_context');
        $ctx = $ctxAttr instanceof PermissionContext
            ? $ctxAttr
            : $this->contextFactory?->createFromRequest($request);
        if (!$ctx instanceof PermissionContext || !$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return false;
        }

        return $this->permissionGuard->canView($ctx, 'system_updates')
            || $this->permissionGuard->canAction($ctx, 'edit', 'server_instances')
            || $this->permissionGuard->canTool($ctx, 'server_instances');
    }

    /**
     * @param array{allowed: bool, mode: string, setCookieToken: ?string} $bypassResult
     */
    private function forwardWithBypassBanner(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
        array $bypassResult,
    ): ResponseInterface {
        $this->twig?->addGlobal('offline_mode_banner', true);
        $enriched = $request->withAttribute('offline_mode_banner', true);
        $response = $handler->handle($enriched)
            ->withHeader(self::BYPASS_HEADER_NAME, $bypassResult['mode'])
            ->withHeader('Cache-Control', 'private, no-store');

        $tokenToSet = $bypassResult['setCookieToken'];
        if ($tokenToSet !== null) {
            $secureAttr = ClientIpResolver::isHttps($request) ? '; Secure' : '';
            $cookieHeader = self::PREVIEW_COOKIE_NAME . '=' . rawurlencode($tokenToSet)
                . '; Path=/; Max-Age=900; HttpOnly; SameSite=Lax' . $secureAttr;
            $response = $response->withAddedHeader('Set-Cookie', $cookieHeader);
        }

        return $response;
    }

    private function isExemptControlOrAuthPath(ServerRequestInterface $request): bool
    {
        $path = rtrim($request->getUri()->getPath(), '/') ?: '/';
        if (preg_match('#^/api/v1/(?:[a-z0-9_-]+/)?cluster/#', $path . '/') === 1) {
            return true;
        }
        if ($this->activeTier->descriptor()->exposesGuestPlane()) {
            return false;
        }

        $staffPrefix = '/' . $this->activeTier->folderName();

        return $path === '/login'
            || $path === $staffPrefix . '/login'
            || str_starts_with($path, '/api/v1/auth/')
            || str_starts_with($path, '/api/v1/' . $this->activeTier->folderName() . '/guest/auth/')
            || str_starts_with($path, '/api/v1/sudo/')
            || str_starts_with($path, '/api/v1/guest/ui/');
    }

    /**
     * @param array<string, mixed> $state
     */
    private function buildOfflineResponse(ServerRequestInterface $request, array $state): ResponseInterface
    {
        $retryAfter = max(5, (int) ($state['retry_after_seconds'] ?? 120));
        $message = (string) ($state['offline_message'] ?? '');
        $path = $request->getUri()->getPath();
        $isJson = str_starts_with($path, '/api/')
            || str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json')
            || $request->hasHeader('HX-Request');

        if ($isJson) {
            $fallbackMsg = 'Service is temporarily in administrative offline mode. Please retry shortly.';
            $effectiveMsg = $message !== '' ? $message : $fallbackMsg;

            return (new ApiJsonResponder($this->responseFactory))->payload([
                'success'     => false,
                'status'      => false,
                'http_status' => 503,
                'error_code'  => 'SYSTEM_OFFLINE',
                'message'     => $effectiveMsg,
                'error'       => [
                    'code'        => 'SYSTEM_OFFLINE',
                    'message'     => $effectiveMsg,
                    'tier'        => $this->activeTier->value,
                    'retry_after' => $retryAfter,
                ],
            ], 503)
                ->withHeader('Content-Type', 'application/json; charset=UTF-8')
                ->withHeader('Retry-After', (string) $retryAfter)
                ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        $response = $this->responseFactory->createResponse(503)
            ->withHeader('Retry-After', (string) $retryAfter)
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        $locale = $this->resolveLocale($request);
        $response->getBody()->write(OfflineHtmlRenderer::renderOfflineMode($locale, $message, $retryAfter));

        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    private function resolveLocale(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('locale');
        if (is_string($attr) && trim($attr) !== '') {
            return trim($attr);
        }
        $acceptLang = strtolower($request->getHeaderLine('Accept-Language'));

        return str_starts_with($acceptLang, 'pl') ? 'pl' : 'en';
    }
}
