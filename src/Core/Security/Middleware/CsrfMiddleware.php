<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\SecurityAuditLogger;
use App\Core\Security\Csrf\CsrfTokenManagerInterface;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Csrf\CsrfTokenInterface;

/**
 * Universal CSRF Protection Middleware.
 *
 * Enforces CSRF token validation on unsafe HTTP methods (POST, PUT, DELETE, PATCH).
 * Extracts tokens from X-CSRF-Token header, X-XSRF-Token header, or _csrf body parameter.
 * Automatically injects active X-CSRF-Token response header for HTMX synchronization.
 *
 * @package App\Core\Security\Middleware
 */
readonly class CsrfMiddleware implements MiddlewareInterface
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];
    private const string CSRF_HEADER = 'X-CSRF-Token';
    private const string LOGIN_PATH = '/login';

    /**
     * CsrfMiddleware constructor.
     *
     * @param CsrfTokenManagerInterface $csrfTokenManager CSRF token manager contract.
     * @param ResponseFactoryInterface  $responseFactory  PSR-17 response factory.
     * @param SecurityAuditLogger|null  $securityLogger   Optional security audit logger.
     */
    public function __construct(
        private CsrfTokenManagerInterface $csrfTokenManager,
        private ResponseFactoryInterface  $responseFactory,
        private ?SecurityAuditLogger      $securityLogger = null,
    ) {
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
            || $path === '/.well-known/carddav'
            || preg_match('#^(?:/[a-z][a-z0-9_-]{0,31})?/dav(?:/|$)#i', $path) === 1;

        if ($isExemptPath) {
            return $handler->handle($request);
        }

        if (!in_array($method, self::SAFE_METHODS, true)) {
            $token = $this->extractToken($request);

            if (!$this->csrfTokenManager->validateToken($token)) {
                $ip = ClientIpResolver::fromEnvironment()->resolve($request);
                $reqId = $request->getHeaderLine('X-Request-ID') ?: null;
                $this->securityLogger?->logCsrfViolation($ip, (string) $request->getUri(), $reqId);

                return $this->createForbiddenResponse($request);
            }
        }

        $response = $handler->handle($request);
        $outboundToken = $this->csrfTokenManager instanceof CsrfTokenInterface
            ? $this->csrfTokenManager->getValue()
            : $this->csrfTokenManager->getToken();

        return $response->withHeader(self::CSRF_HEADER, $outboundToken);
    }

    /**
     * Extracts submitted CSRF token from HTTP headers or request body.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @return string Extracted token string or empty string.
     */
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

    /**
     * Builds standard 403 Forbidden response.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @return ResponseInterface Formatted 403 response.
     */
    private function createForbiddenResponse(ServerRequestInterface $request): ResponseInterface
    {
        $isHtmx = $request->hasHeader('HX-Request');
        $accept = $request->getHeaderLine('Accept');

        if ($isHtmx || str_contains($accept, 'application/json')) {
            $response = $this->responseFactory->createResponse(403);
            $payload = json_encode([
                'status' => false,
                'message' => 'Forbidden: Invalid or missing CSRF token.',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $response->getBody()->write($payload !== false ? $payload : '{}');
            return $response->withHeader('Content-Type', 'application/json');
        }

        $path = $request->getUri()->getPath();
        if ($path === self::LOGIN_PATH || str_ends_with($path, self::LOGIN_PATH)) {
            $safeTarget = SafeRedirectPathNormalizer::isSafe($path) ? $path : self::LOGIN_PATH;
            if ($safeTarget === self::LOGIN_PATH) {
                $safeTarget = $this->resolveTierLoginPath($request);
            }
            return $this->responseFactory->createResponse(303)
                ->withHeader('Location', $safeTarget . '?error=session_expired');
        }

        $response = $this->responseFactory->createResponse(403);
        $response->getBody()->write('Forbidden: Invalid or missing CSRF token.');
        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    private function resolveTierLoginPath(ServerRequestInterface $request): string
    {
        $reqTier = $request->getAttribute('request_tier') ?? $request->getAttribute('app_tier');
        if ($reqTier instanceof AppTier) {
            return '/' . $reqTier->folderName() . self::LOGIN_PATH;
        }
        $basePath = strtolower(trim((string) $request->getAttribute('base_path', ''), '/'));
        $tierFromBase = $basePath !== '' ? AppTier::tryFromProfile($basePath) : null;

        return $tierFromBase !== null
            ? ('/' . $tierFromBase->folderName() . self::LOGIN_PATH)
            : self::LOGIN_PATH;
    }
}
