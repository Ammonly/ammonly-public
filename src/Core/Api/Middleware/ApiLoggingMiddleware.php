<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiLogContextHolder;
use App\Core\Api\Domain\Model\ApiLogDetail;
use App\Core\Api\Domain\Model\ApiLogEntry;
use App\Core\Api\Domain\Model\ApiLoggingMode;
use App\Core\Api\Domain\Repository\ApiLoggerInterface;
use App\Core\Api\Domain\Service\PayloadSanitizer;
use App\Core\Security\Http\ClientIpResolver;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * REST & HTMX API Logging and Performance Monitoring Middleware (OWASP / NIST AU-3 / AU-12).
 *
 * Intercepts API requests, measures execution time, peak memory usage, status codes,
 * and records access logs adhering to Standard, Full, or Smart-Hybrid logging modes.
 *
 * @package App\Core\Api\Middleware
 */
final readonly class ApiLoggingMiddleware implements MiddlewareInterface
{
    /**
     * ApiLoggingMiddleware constructor.
     *
     * @param ApiLoggerInterface    $apiLogger        API Logger repository.
     * @param PayloadSanitizer      $payloadSanitizer Sensitive data redactor.
     * @param ApiLoggingMode        $mode             Logging mode (Standard, Full, Smart-Hybrid).
     * @param float                 $slowThresholdMs  Execution time threshold in milliseconds for slow request capture.
     * @param ClientIpResolver|null $ipResolver       Optional trusted-proxy aware client IP resolver.
     */
    public function __construct(
        private ApiLoggerInterface $apiLogger,
        private PayloadSanitizer   $payloadSanitizer,
        private ApiLoggingMode     $mode = ApiLoggingMode::SMART_HYBRID,
        private float              $slowThresholdMs = 500.0,
        private ?ClientIpResolver  $ipResolver = null,
    ) {
    }

    /**
     * Processes request, measures latency and writes audit log entry.
     *
     * @param ServerRequestInterface  $request Server request.
     * @param RequestHandlerInterface $handler Request handler.
     * @return ResponseInterface Handled response.
     * @throws Throwable Re-throws exception after logging.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $startTime = hrtime(true);
        $requestId = $this->resolveRequestId($request);
        $rawRequestBody = $this->captureRequestBody($request);
        $existingHolder = $request->getAttribute(ApiLogContextHolder::ATTRIBUTE_NAME);
        $logHolder = $existingHolder instanceof ApiLogContextHolder ? $existingHolder : new ApiLogContextHolder();
        $logHolder->enrichFromRequest($request);
        $trackedRequest = $request->withAttribute(ApiLogContextHolder::ATTRIBUTE_NAME, $logHolder);

        $response = null;
        $caughtException = null;
        $statusCode = 0;

        try {
            $response = $handler->handle($trackedRequest);
            $statusCode = $response->getStatusCode();
            return $response;
        } catch (\Exception | \Error $e) {
            $caughtException = $e;
            $statusCode = $e->getCode() >= 400 && $e->getCode() <= 599 ? (int) $e->getCode() : 500;
            throw $e;
        } finally {
            $durationMs = (hrtime(true) - $startTime) / 1e6;
            $memoryPeak = memory_get_peak_usage(true);

            $this->recordLog(
                $trackedRequest,
                $response,
                $rawRequestBody,
                $requestId,
                [
                    'status'      => $statusCode,
                    'duration_ms' => $durationMs,
                    'memory_peak' => $memoryPeak,
                    'exception'   => $caughtException,
                ]
            );
        }
    }

    /**
     * Compiles and persists log entry and optional payload details.
     *
     * @param ServerRequestInterface $request Incoming request.
     * @param ResponseInterface|null $response Returned response if any.
     * @param string $rawRequestBody Captured request payload.
     * @param string $requestId Request trace ID.
     * @param array<string, mixed> $stats Execution status, duration, memory, and exception.
     * @return void
     */
    private function recordLog(
        ServerRequestInterface $request,
        ?ResponseInterface     $response,
        string                 $rawRequestBody,
        string                 $requestId,
        array                  $stats,
    ): void {
        $statusCode = (int) ($stats['status'] ?? 0);
        $durationMs = (float) ($stats['duration_ms'] ?? 0.0);
        $memoryPeak = (int) ($stats['memory_peak'] ?? 0);
        /** @var Throwable|null $exception */
        $exception  = $stats['exception'] ?? null;

        $isSlow = $durationMs >= $this->slowThresholdMs;
        $isError = $statusCode >= 400 || $statusCode === 0;
        $isAborted = $statusCode === 0 || $statusCode === 499 || $statusCode === 504;

        $logLevel = match (true) {
            $statusCode >= 500 || ($exception !== null) => 'error',
            $statusCode >= 400 || $isSlow                => 'warning',
            default                                      => 'info',
        };

        $holderAttr = $request->getAttribute(ApiLogContextHolder::ATTRIBUTE_NAME);
        $holder = $holderAttr instanceof ApiLogContextHolder ? $holderAttr : new ApiLogContextHolder();

        $routePattern = (string) ($holder->routePattern
            ?? $request->getAttribute('route_pattern')
            ?? $request->getAttribute('_route_pattern')
            ?? $request->getUri()->getPath());

        $ipAddress = $this->resolveClientIp($request);
        $userAgent = $request->getHeaderLine('User-Agent');
        $responseBytes = $response !== null ? (int) ($response->getBody()->getSize() ?? 0) : 0;

        $userId = $holder->userId
            ?? $this->resolveIntAttribute($request, ['user_id', 'actor_user_id', 'current_user_id']);
        $apiKeyId = $holder->apiKeyId ?? $this->resolveIntAttribute($request, ['api_key_id']);
        $clientInstanceId = $holder->clientInstanceId
            ?? $this->resolveIntAttribute($request, ['client_instance_id', 'instance_id']);
        $actorTierId = $holder->actorTierId
            ?? $this->resolveIntAttribute($request, ['actor_tier_id', 'tier_id']);
        $apiPlane = $holderAttr instanceof ApiLogContextHolder
            ? $holderAttr->apiPlane
            : (string) ($request->getAttribute('api_plane') ?? 'user');

        $shouldCapture = $this->mode->shouldCapturePayload($statusCode, $durationMs, $this->slowThresholdMs);

        $entry = new ApiLogEntry(
            requestId:        $requestId,
            httpMethod:       $request->getMethod(),
            routePattern:     $routePattern,
            requestUri:       $this->payloadSanitizer->sanitizeUri((string) $request->getUri()),
            statusCode:       $statusCode,
            durationMs:       $durationMs,
            memoryPeakBytes:  $memoryPeak,
            responseBytes:    $responseBytes,
            ipAddress:        $ipAddress,
            userAgent:        $userAgent,
            logLevel:         $logLevel,
            isSlow:           $isSlow,
            isError:          $isError,
            isAborted:        $isAborted,
            hasPayloadDump:   $shouldCapture,
            createdAt:        new DateTimeImmutable(),
            clientInstanceId: $clientInstanceId,
            userId:           $userId,
            apiKeyId:         $apiKeyId,
            apiPlane:         $apiPlane,
            actorTierId:      $actorTierId,
        );

        $detail = null;
        if ($shouldCapture) {
            $detail = $this->buildDetail(
                $request,
                $response,
                $rawRequestBody,
                $requestId,
                $exception
            );
        }

        $this->apiLogger->logRequest($entry, $detail);
    }

    /**
     * Builds sanitized detail dump for full or error logging.
     *
     * @param ServerRequestInterface $request        Incoming request.
     * @param ResponseInterface|null $response       Returned response.
     * @param string                 $rawRequestBody Captured request body.
     * @param string                 $requestId      Request trace ID.
     * @param Throwable|null         $exception      Exception if thrown.
     * @return ApiLogDetail Sanitized detail value object.
     */
    private function buildDetail(
        ServerRequestInterface $request,
        ?ResponseInterface     $response,
        string                 $rawRequestBody,
        string                 $requestId,
        ?Throwable             $exception,
    ): ApiLogDetail {
        $sanitizedReqHeaders = $this->payloadSanitizer->sanitizeHeaders($request->getHeaders());
        $sanitizedReqPayload = $this->payloadSanitizer->sanitizePayload($rawRequestBody);

        $sanitizedResHeaders = $response !== null
            ? $this->payloadSanitizer->sanitizeHeaders($response->getHeaders())
            : [];

        $rawResponseBody = '';
        if ($response !== null) {
            $stream = $response->getBody();
            if ($stream->isSeekable()) {
                $rawResponseBody = (string) $stream;
                $stream->rewind();
            }
        }
        $sanitizedResPayload = $this->payloadSanitizer->sanitizePayload($rawResponseBody);

        return new ApiLogDetail(
            requestId:        $requestId,
            requestHeaders:   (string) json_encode($sanitizedReqHeaders, JSON_UNESCAPED_SLASHES),
            requestPayload:   $sanitizedReqPayload,
            responseHeaders:  (string) json_encode($sanitizedResHeaders, JSON_UNESCAPED_SLASHES),
            responsePayload:  $sanitizedResPayload,
            exceptionClass:   $exception !== null ? $exception::class : null,
            exceptionMessage: $exception?->getMessage(),
            exceptionTrace:   $exception?->getTraceAsString(),
        );
    }

    /**
     * Extracts request correlation ID.
     *
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @return string Validated or generated UUID string.
     */
    private function resolveRequestId(ServerRequestInterface $request): string
    {
        $attrId = $request->getAttribute(RequestIdMiddleware::ATTRIBUTE_NAME);
        if (is_string($attrId) && $attrId !== '' && strlen($attrId) <= 64) {
            return $attrId;
        }

        $headerId = trim($request->getHeaderLine(RequestIdMiddleware::HEADER_NAME));
        if (preg_match('/^[a-zA-Z0-9_\-]{8,64}$/', $headerId) === 1) {
            return $headerId;
        }

        return bin2hex(random_bytes(16));
    }

    /**
     * Safely reads request stream body and rewinds stream pointer.
     *
     * @param ServerRequestInterface $request Incoming request.
     * @return string Raw request body string.
     */
    private function captureRequestBody(ServerRequestInterface $request): string
    {
        $stream = $request->getBody();
        if (!$stream->isReadable()) {
            return '';
        }

        $content = (string) $stream;
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $content;
    }

    /**
     * Resolves client IP address with proxy header validation.
     *
     * @param ServerRequestInterface $request Request instance.
     * @return string Remote client IP address.
     */
    private function resolveClientIp(ServerRequestInterface $request): string
    {
        return ($this->ipResolver ?? ClientIpResolver::fromEnvironment())->resolve($request);
    }

    /**
     * Resolves integer attribute from request attributes.
     *
     * @param ServerRequestInterface $request Request instance.
     * @param list<string>          $keys    Attribute key names in order of priority.
     * @return int|null Resolved integer value or null.
     */
    private function resolveIntAttribute(ServerRequestInterface $request, array $keys): ?int
    {
        foreach ($keys as $k) {
            $val = $request->getAttribute($k);
            if ($val !== null && is_numeric($val) && (int) $val > 0) {
                return (int) $val;
            }
        }

        return null;
    }
}
