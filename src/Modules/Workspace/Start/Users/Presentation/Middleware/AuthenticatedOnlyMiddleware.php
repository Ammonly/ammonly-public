<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Access Control Middleware for Authenticated Only Routes.
 *
 * Redirects guest users to /login when attempting to access protected routes and enforces
 * mandatory MFA enrollment session lockdowns (`mfa_enrollment_required === true`).
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Middleware
 */
readonly class AuthenticatedOnlyMiddleware implements MiddlewareInterface
{
    private const string MIME_JSON = 'application/json; charset=UTF-8';

    /**
     * AuthenticatedOnlyMiddleware constructor.
     *
     * @param CurrentUser $currentUser Current identity user service instance.
     * @param ResponseFactoryInterface $responseFactory PSR-7 Response factory.
     * @param SessionInterface|null $session Optional active session for mandatory MFA enrollment gates.
     */
    public function __construct(
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private ?SessionInterface $session = null
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->currentUser->isGuest()) {
            return $this->handleGuestAccess($request);
        }

        if (
            $this->session !== null
            && $this->session->get('mfa_enrollment_required') === true
            && !$this->isAllowedDuringMfaEnrollment($request)
        ) {
            return $this->handleMandatoryMfaEnrollment($request);
        }

        return $handler->handle($request);
    }

    private function isAllowedDuringMfaEnrollment(ServerRequestInterface $request): bool
    {
        $rawPath = (string) $request->getUri()->getPath();
        $basePath = rtrim($this->resolveBasePath($request), '/');
        $normalized = $basePath !== '' && str_starts_with($rawPath, $basePath . '/')
            ? substr($rawPath, strlen($basePath))
            : $rawPath;

        foreach (TierRegistry::names() as $tierName) {
            $tierPrefix = '/' . $tierName . '/';
            if (str_starts_with($normalized, $tierPrefix)) {
                $normalized = substr($normalized, strlen($tierPrefix) - 1);
                break;
            }
        }

        $clean = rtrim($normalized, '/') ?: '/';
        $allowedExact = [
            '/profile', '/account/security', '/logout',
            '/api/v1/auth/logout', '/api/v1/auth/session-status', '/api/v1/auth/session-keepalive',
        ];
        if (in_array($clean, $allowedExact, true)) {
            return true;
        }

        foreach (['/api/v1/user/mfa', '/api/v1/user/webauthn', '/api/v1/auth/webauthn', '/auth/sso/'] as $prefix) {
            if (str_starts_with($clean, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function handleMandatoryMfaEnrollment(ServerRequestInterface $request): ResponseInterface
    {
        $basePath = rtrim($this->resolveBasePath($request), '/');
        $rawPath = (string) $request->getUri()->getPath();
        $isGuestCapable = false;
        foreach (TierRegistry::all() as $desc) {
            $seg = '/' . $desc->folderName;
            if (
                ($desc->hasCapability('cms') || $desc->exposesGuestPlane())
                && (str_ends_with($basePath, $seg) || str_starts_with($rawPath, $seg . '/'))
            ) {
                $isGuestCapable = true;
                break;
            }
        }
        $targetPath = $isGuestCapable ? '/account/security?mfa_setup=1' : '/profile?mfa_setup=1';
        $enrollmentUrl = $basePath . $targetPath;
        if ($request->hasHeader('HX-Request')) {
            return $this->responseFactory->createResponse(403)
                ->withHeader('HX-Redirect', $enrollmentUrl)
                ->withHeader('Content-Type', 'text/plain');
        }

        $path = (string) $request->getUri()->getPath();
        $isApiPath = str_starts_with($path, '/api/') || str_contains($path, '/api/v1/');
        $accept = $request->getHeaderLine('Accept');
        $isJson = str_contains($accept, 'application/json');
        $isXhr = strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest';

        if ($isApiPath || $isJson || $isXhr) {
            $msg = 'Mandatory MFA enrollment required before accessing resources.';

            return (new ApiJsonResponder($this->responseFactory))->payload([
                'status'                  => false,
                'success'                 => false,
                'http_status'             => 403,
                'error_code'              => 'MFA_ENROLLMENT_REQUIRED',
                'mfa_enrollment_required' => true,
                'mfa_enrollment_url'      => $enrollmentUrl,
                'error'                   => $msg,
                'message'                 => $msg,
            ], 403)->withHeader('Content-Type', self::MIME_JSON);
        }

        return $this->responseFactory->createResponse(302)->withHeader('Location', $enrollmentUrl);
    }

    /**
     * Generates appropriate unauthorized response based on request protocol headers.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @return ResponseInterface 302, 401 JSON, or 401 with HX-Redirect header.
     */
    private function handleGuestAccess(ServerRequestInterface $request): ResponseInterface
    {
        $loginTarget = $this->resolveBasePath($request) . '/login';
        if ($request->hasHeader('HX-Request')) {
            return $this->responseFactory->createResponse(401)
                ->withHeader('HX-Redirect', $loginTarget)
                ->withHeader('Content-Type', 'text/plain');
        }

        $path = (string) $request->getUri()->getPath();
        $isApiPath = str_starts_with($path, '/api/') || str_contains($path, '/api/v1/');
        $accept = $request->getHeaderLine('Accept');
        $isJson = str_contains($accept, 'application/json');
        $isXhr  = strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest';

        if ($isApiPath || $isJson || $isXhr) {
            return (new ApiJsonResponder($this->responseFactory))
                ->error('Authentication required.', 401, null, 'UNAUTHORIZED', $request)
                ->withHeader('Content-Type', self::MIME_JSON);
        }

        return $this->responseFactory->createResponse(302)->withHeader('Location', $loginTarget);
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $baseAttr = $request->getAttribute('base_path');
        if ($baseAttr !== null && is_string($baseAttr)) {
            return $baseAttr;
        }

        $host = $request->getUri()->getHost();
        if (defined('AMMONLY_APP_PROFILE')) {
            return AppTier::fromProfile((string) AMMONLY_APP_PROFILE)->baseUri($host);
        }

        $path = (string) $request->getUri()->getPath();
        return (new TierPrefixResolver())->resolveTier($path)->baseUri($host);
    }
}
