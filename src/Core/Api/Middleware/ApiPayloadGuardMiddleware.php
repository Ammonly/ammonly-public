<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ResolvedApiRouteContext;
use App\Core\Security\Tier\Policy\ConfiguredPublicApiRouteMatcher;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * REST API Payload Guard Middleware (OWASP ASVS 13.2.3 / NIST SC-5).
 *
 * Enforces maximum request body size (413) — including chunked / unknown-size streams via bounded reads —
 * and Content-Type: application/json (415) on state-modifying REST endpoints (`POST`/`PUT`/`PATCH`/`DELETE`).
 *
 * @package App\Core\Api\Middleware
 */
final readonly class ApiPayloadGuardMiddleware implements MiddlewareInterface
{
    use ApiResponseTrait;

    /** @var int Default max payload size in bytes (2 MB). */
    public const int DEFAULT_MAX_BODY_BYTES = 2097152;

    /** @var int Default max multipart payload size in bytes (10 MB). */
    public const int DEFAULT_MAX_MULTIPART_BYTES = 10485760;

    /** @var int Max template package archive body bytes (25 MB raw / ~34 MB base64 envelope). */
    private const int MAX_TEMPLATE_IMPORT_BYTES = 35_651_584;

    /** @var list<string> HTTP methods requiring media-type validation when carrying a body. */
    private const array BODY_ENFORCED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if (in_array($method, ['TRACE', 'TRACK'], true)) {
            return $this->jsonError(
                $this->responseFactory,
                'Method Not Allowed: HTTP diagnostic methods TRACE/TRACK are disabled.',
                405
            )->withHeader('Allow', 'GET, POST, PUT, PATCH, DELETE, OPTIONS, HEAD');
        }
        $guardResult = $this->validatePayloadBoundsAndMediaType($request, $method);
        if ($guardResult instanceof ResponseInterface) {
            return $guardResult;
        }

        return $handler->handle($guardResult);
    }

    private function validatePayloadBoundsAndMediaType(
        ServerRequestInterface $request,
        string $method,
    ): ServerRequestInterface|ResponseInterface {
        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        $isMultipart = str_contains($contentType, 'multipart/form-data');
        $effectiveLimit = $this->resolveEffectiveByteLimit($request, $isMultipart);
        [$payloadBytes, $request] = $this->measurePayloadBytes($request, $method, $effectiveLimit);

        if ($payloadBytes > $effectiveLimit) {
            $msg = $isMultipart
                ? 'Payload Too Large: Request body exceeds maximum allowed limit of 10MB.'
                : 'Payload Too Large: Request body exceeds maximum allowed limit.';

            return $this->jsonError($this->responseFactory, $msg, 413);
        }

        $hasTransferEncoding = trim($request->getHeaderLine('Transfer-Encoding')) !== '';
        $hasBody = $payloadBytes > 0
            || ($hasTransferEncoding && in_array($method, self::BODY_ENFORCED_METHODS, true));
        if ($hasBody && !$this->isPermittedMediaType($method, $contentType, $isMultipart, $request)) {
            return $this->jsonError(
                $this->responseFactory,
                'Unsupported Media Type: Request Content-Type must be application/json.',
                415
            );
        }

        return $request;
    }

    /**
     * @return array{0: int, 1: ServerRequestInterface}
     */
    private function measurePayloadBytes(
        ServerRequestInterface $request,
        string $method,
        int $effectiveLimit
    ): array {
        $hasContentLength = trim($request->getHeaderLine('Content-Length')) !== '';
        $declared = $hasContentLength ? (int) $request->getHeaderLine('Content-Length') : 0;
        $stream = $request->getBody();
        $streamSize = $stream->getSize();
        if ($hasContentLength || $streamSize !== null || !in_array($method, self::BODY_ENFORCED_METHODS, true)) {
            return [max($declared, $streamSize ?? 0), $request];
        }
        if (!$stream->isReadable()) {
            return [0, $request];
        }

        $readBytes = 0;
        $buffer = '';
        $cap = $effectiveLimit + 1;
        while (!$stream->eof() && $readBytes < $cap) {
            $chunk = $stream->read(min(8192, $cap - $readBytes));
            if ($chunk === '') {
                break;
            }
            $readBytes += strlen($chunk);
            if ($readBytes <= $effectiveLimit) {
                $buffer .= $chunk;
            }
        }
        if ($stream->isSeekable()) {
            $stream->rewind();
        } elseif ($readBytes <= $effectiveLimit && $buffer !== '') {
            $request = $request->withBody(Stream::create($buffer));
        }

        return [$readBytes, $request];
    }

    private function resolveEffectiveByteLimit(ServerRequestInterface $request, bool $isMultipart): int
    {
        if (str_contains($request->getUri()->getPath(), '/view-templates/import')) {
            return self::MAX_TEMPLATE_IMPORT_BYTES;
        }
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $planeLimit = $resolved instanceof ResolvedApiRouteContext
            ? $resolved->plane->maxPayloadBytes()
            : $this->maxBodyBytes;

        return $isMultipart ? max($planeLimit, self::DEFAULT_MAX_MULTIPART_BYTES) : $planeLimit;
    }

    private function isPermittedMediaType(
        string $method,
        string $contentType,
        bool $isMultipart,
        ServerRequestInterface $request,
    ): bool {
        if (!in_array($method, self::BODY_ENFORCED_METHODS, true)) {
            return true;
        }
        $rawPath = $request->getUri()->getPath();
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $normalizedPath = $resolved instanceof ResolvedApiRouteContext
            ? $resolved->normalizedHandlerPath
            : $this->normalizePublicIntegrationPath($rawPath);

        $isJson = str_contains($contentType, 'application/json')
            || str_contains($contentType, '+json')
            || str_contains($contentType, 'application/csp-report');
        $isUpload = $isMultipart && ($this->isUploadRoute($rawPath) || $this->isUploadRoute($normalizedPath));
        $permitted = $isJson || $isUpload;
        if (
            !$permitted
            && str_contains(strtolower($normalizedPath), '/integrations/')
            && ConfiguredPublicApiRouteMatcher::matches($normalizedPath)
        ) {
            $permitted = array_any(
                ['application/x-www-form-urlencoded', 'application/xml', 'text/xml', 'text/plain'],
                static fn(string $mime): bool => str_contains($contentType, $mime)
            );
        }

        return $permitted;
    }

    private function normalizePublicIntegrationPath(string $path): string
    {
        return preg_replace(
            '#^/api/v1/(?:[a-z0-9_-]{1,64}/)?(?:guest/)?(integrations/.*)$#i',
            '/api/v1/$1',
            $path
        ) ?? $path;
    }

    private function isUploadRoute(string $path): bool
    {
        return (bool) preg_match(
            '#[/-](?:upload|import|documents|attachment|attachments|media|avatar|logo)(?:[/-]|$)#i',
            $path
        );
    }
}
