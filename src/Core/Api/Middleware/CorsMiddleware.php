<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Cross-Origin Resource Sharing (CORS) Middleware (OWASP ASVS 13.2.1 / OWASP API8:2023).
 *
 * Handles pre-flight OPTIONS requests and applies standard CORS headers to API responses.
 *
 * @package App\Core\Api\Middleware
 */
final readonly class CorsMiddleware implements MiddlewareInterface
{
    /** @var string Default allowed methods list. */
    private const string DEFAULT_METHODS = 'GET, POST, PUT, DELETE, PATCH, OPTIONS';

    /** @var string Default allowed headers list. */
    private const string DEFAULT_HEADERS = 'Authorization, Content-Type, X-Request-ID, '
        . 'Idempotency-Key, If-None-Match, X-CSRF-Token, X-API-Key, X-Ammonly-Tier';

    private TrustedDomainService $trustedDomainService;

    /**
     * CorsMiddleware constructor.
     *
     * @param ResponseFactoryInterface   $responseFactory      PSR-17 response factory.
     * @param string                     $allowedOrigins       Fallback allowed origins.
     * @param string                     $allowedMethods       Allowed HTTP methods.
     * @param string                     $allowedHeaders       Allowed headers.
     * @param int                        $maxAge               Preflight cache max age in seconds.
     * @param TrustedDomainService|null  $trustedDomainService Trusted domain validator.
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private string $allowedOrigins = '',
        private string $allowedMethods = self::DEFAULT_METHODS,
        private string $allowedHeaders = self::DEFAULT_HEADERS,
        private int $maxAge = 86400,
        ?TrustedDomainService $trustedDomainService = null
    ) {
        $this->trustedDomainService = $trustedDomainService ?? new TrustedDomainService();
    }

    /**
     * Processes incoming request and applies CORS policy.
     *
     * @param ServerRequestInterface  $request Server request.
     * @param RequestHandlerInterface $handler Request handler.
     * @return ResponseInterface Response with CORS headers.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');
        $resolvedOrigin = $this->resolveOriginHeader($origin);

        if ($request->getMethod() === 'OPTIONS') {
            $response = $this->responseFactory->createResponse(204);

            return $this->attachCorsHeaders($response, $resolvedOrigin);
        }

        $response = $handler->handle($request);

        return $this->attachCorsHeaders($response, $resolvedOrigin);
    }

    /**
     * Resolves allowed Origin header value based on trusted domains configuration.
     *
     * @param string $origin Raw Origin header.
     * @return string Allowed origin value.
     */
    private function resolveOriginHeader(string $origin): string
    {
        if ($origin !== '') {
            $trusted = $this->trustedDomainService->resolveAllowedCorsOrigin($origin);
            if ($trusted !== null) {
                return $trusted;
            }
        }

        return $this->allowedOrigins;
    }

    /**
     * Attaches standard CORS headers to response.
     *
     * @param ResponseInterface $response Target response.
     * @param string            $origin   Resolved origin value.
     * @return ResponseInterface Augmented response.
     */
    private function attachCorsHeaders(ResponseInterface $response, string $origin): ResponseInterface
    {
        if ($origin === '') {
            return $response->withAddedHeader('Vary', 'Origin');
        }

        $res = $response
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Allow-Methods', $this->allowedMethods)
            ->withHeader('Access-Control-Allow-Headers', $this->allowedHeaders)
            ->withHeader('Access-Control-Max-Age', (string) $this->maxAge);

        if ($origin !== '*') {
            $res = $res->withAddedHeader('Vary', 'Origin');
        }

        return $res;
    }
}
