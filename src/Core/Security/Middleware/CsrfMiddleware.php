<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\SecurityAuditLogger;
use App\Core\Security\Csrf\CsrfForbiddenResponseRenderer;
use App\Core\Security\Csrf\CsrfTokenManagerInterface;
use App\Core\Security\Csrf\GuestUiPreferenceSameOriginPolicy;
use App\Core\Security\Http\ClientIpResolver;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Csrf\CsrfTokenInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Universal CSRF Protection Middleware.
 *
 * Enforces CSRF token validation on unsafe HTTP methods (POST, PUT, DELETE, PATCH).
 * Extracts tokens from X-CSRF-Token header, X-XSRF-Token header, or _csrf body parameter.
 * Automatically injects active X-CSRF-Token response header for HTMX synchronization.
 */
readonly class CsrfMiddleware implements MiddlewareInterface
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];
    private const string CSRF_HEADER = 'X-CSRF-Token';

    private CsrfForbiddenResponseRenderer $forbiddenRenderer;
    private GuestUiPreferenceSameOriginPolicy $guestPreferencePolicy;

    public function __construct(
        private CsrfTokenManagerInterface $csrfTokenManager,
        private ResponseFactoryInterface $responseFactory,
        private ?SecurityAuditLogger $securityLogger = null,
        private ?SessionInterface $session = null,
        ?TrustedDomainService $trustedDomains = null,
    ) {
        $domains = $trustedDomains ?? new TrustedDomainService();
        $this->forbiddenRenderer = new CsrfForbiddenResponseRenderer($this->responseFactory, $domains);
        $this->guestPreferencePolicy = new GuestUiPreferenceSameOriginPolicy($domains);
    }

    /**
     * {@inheritdoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        $path = $request->getUri()->getPath();
        $isExemptPath = $path === '/api/v1/logs/csp-violation'
            || $path === '/api/v1/logs/js-error'
            || $path === '/.well-known/caldav'
            || $path === '/.well-known/carddav';

        if ($isExemptPath) {
            return $handler->handle($request);
        }

        if (!in_array($method, self::SAFE_METHODS, true)) {
            $token = $this->extractToken($request);

            if (!$this->csrfTokenManager->validateToken($token)) {
                $hasAuthActor = $this->hasAuthenticatedActor($request);
                if (!$this->guestPreferencePolicy->isPermittedGuestPreferenceRequest($request, $hasAuthActor)) {
                    if (!$this->forbiddenRenderer->isUnauthenticatedLogoutRequest($request, $hasAuthActor)) {
                        $ip = ClientIpResolver::fromEnvironment()->resolve($request);
                        $reqId = $request->getHeaderLine('X-Request-ID') ?: null;
                        $this->securityLogger?->logCsrfViolation($ip, (string) $request->getUri(), $reqId);
                    }

                    return $this->forbiddenRenderer->render($request, $hasAuthActor, $this->session);
                }
            }
        }

        $response = $handler->handle($request);
        $outboundToken = $this->csrfTokenManager instanceof CsrfTokenInterface
            ? $this->csrfTokenManager->getValue()
            : $this->csrfTokenManager->getToken();

        return $response->withHeader(self::CSRF_HEADER, $outboundToken);
    }

    private function hasAuthenticatedActor(ServerRequestInterface $request): bool
    {
        $hasRequestActor = (int) ($request->getAttribute('user_id') ?? 0) > 0
            || is_array($request->getAttribute('user'))
            || (int) ($request->getAttribute('cms_customer_id') ?? 0) > 0
            || (int) ($request->getAttribute('portal_actor_id') ?? 0) > 0;
        if ($hasRequestActor) {
            return true;
        }
        if ($this->session === null || !$this->session->isActive()) {
            return false;
        }

        return (int) $this->session->get('user_id', 0) > 0
            || is_array($this->session->get('user'))
            || (int) $this->session->get('cms_customer_id', 0) > 0
            || (int) $this->session->get('portal_actor_id', 0) > 0;
    }

    private function extractToken(ServerRequestInterface $request): string
    {
        $headerToken = $this->extractTokenFromHeaders($request);
        if ($headerToken !== '') {
            return $headerToken;
        }

        $bodyToken = $this->extractTokenFromParsedBody($request);
        if ($bodyToken !== '') {
            return $bodyToken;
        }

        return $this->extractTokenFromJsonStream($request);
    }

    private function extractTokenFromHeaders(ServerRequestInterface $request): string
    {
        $token = $request->getHeaderLine(self::CSRF_HEADER);
        if ($token === '') {
            $token = $request->getHeaderLine('X-XSRF-Token');
        }

        return trim($token);
    }

    private function extractTokenFromParsedBody(ServerRequestInterface $request): string
    {
        $body = $request->getParsedBody();
        if (is_array($body)) {
            $candidate = $body['_csrf'] ?? ($body['csrf_token'] ?? null);

            return is_string($candidate) ? trim($candidate) : '';
        }

        return '';
    }

    private function extractTokenFromJsonStream(ServerRequestInterface $request): string
    {
        $stream = $request->getBody();
        $rawBody = (string) $stream;
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        if ($rawBody === '' || !str_starts_with(trim($rawBody), '{')) {
            return '';
        }

        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $candidate = $decoded['_csrf'] ?? ($decoded['csrf_token'] ?? null);

            return is_string($candidate) ? trim($candidate) : '';
        }

        return '';
    }
}
