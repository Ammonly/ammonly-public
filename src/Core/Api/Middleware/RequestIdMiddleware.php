<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Request Correlation ID Middleware (NIST AU-3 / OWASP ASVS V7.1).
 *
 * Extracts incoming X-Request-ID header or generates a cryptographically secure UUIDv4.
 * Injects the request_id attribute into PSR-7 request and sets X-Request-ID response header.
 *
 * @package App\Core\Api\Middleware
 */
final readonly class RequestIdMiddleware implements MiddlewareInterface
{
    /** @var string Request ID header name. */
    public const string HEADER_NAME = 'X-Request-ID';

    /** @var string Request attribute key name. */
    public const string ATTRIBUTE_NAME = 'request_id';

    /**
     * Processes request, ensuring a valid X-Request-ID header on request and response.
     *
     * @param ServerRequestInterface  $request Server request.
     * @param RequestHandlerInterface $handler Request handler.
     * @return ResponseInterface Response with X-Request-ID header attached.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $requestId = $this->resolveRequestId($request);
        $requestWithId = $request->withAttribute(self::ATTRIBUTE_NAME, $requestId);

        $response = $handler->handle($requestWithId);

        return $response->withHeader(self::HEADER_NAME, $requestId);
    }

    /**
     * Resolves incoming request ID or generates a new UUIDv4 string.
     *
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @return string Validated or generated UUID string.
     */
    private function resolveRequestId(ServerRequestInterface $request): string
    {
        $header = $request->getHeaderLine(self::HEADER_NAME);
        if ($header !== '' && preg_match('/^[a-zA-Z0-9_\-]{8,64}$/', $header) === 1) {
            return $header;
        }

        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
