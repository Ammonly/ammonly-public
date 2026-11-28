<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Domain\Model\SecurityEvent;
use App\Core\Audit\Domain\Model\SecurityEventSeverity;
use App\Core\Audit\Domain\Model\SecurityEventType;
use App\Core\Audit\Domain\Repository\SecurityAuditRepositoryInterface;
use App\Core\Security\Http\ClientIpResolver;
use Psr\Http\Message\ServerRequestInterface;

/**
 * High-Level Security Event Audit Logger.
 *
 * Central logging service for security incidents, rate limits, authorization failures,
 * and CSP violations (NIST SP 800-53 AU-2 / AU-3, OWASP ASVS V7.3).
 *
 * @package App\Core\Audit\Application\Service
 */
final readonly class SecurityAuditLogger implements SecurityAuditLoggerInterface
{
    private const string REQUEST_ID_PATTERN = '/^[a-zA-Z0-9._:-]{1,64}$/';

    /**
     * SecurityAuditLogger constructor.
     *
     * @param SecurityAuditRepositoryInterface $repository Repository for security events.
     * @param AuditDataSanitizer               $sanitizer  Sanitizer for redacting sensitive context.
     * @param ClientIpResolver|null            $ipResolver Trusted proxy-aware client IP resolver.
     */
    public function __construct(
        private SecurityAuditRepositoryInterface $repository,
        private AuditDataSanitizer               $sanitizer = new AuditDataSanitizer(),
        private ?ClientIpResolver                $ipResolver = null,
    ) {
    }

    /**
     * Records a security event with proxy-safe IP resolution, server request-ID precedence,
     * and URI/message/context sanitization.
     *
     * @param SecurityEventType            $type      Classified event type.
     * @param SecurityEventSeverity        $severity  Severity level.
     * @param string                       $message   Incident description.
     * @param array<string, mixed>         $context   Additional metadata context.
     * @param ServerRequestInterface|null  $request   Optional PSR-7 server request.
     * @param int|null                     $actorId   Optional actor user ID.
     * @return int Persisted record ID.
     */
    public function log(
        SecurityEventType       $type,
        SecurityEventSeverity   $severity,
        string                  $message,
        array                   $context = [],
        ?ServerRequestInterface $request = null,
        ?int                    $actorId = null
    ): int {
        $ip = '127.0.0.1';
        $ua = null;
        $uri = null;
        $method = null;
        $reqId = null;

        if ($request !== null) {
            $resolver = $this->ipResolver ?? ClientIpResolver::fromEnvironment();
            $ip = $resolver->resolve($request);
            $ua = str_replace(["\r", "\n"], '', $request->getHeaderLine('User-Agent'));
            $uri = $this->sanitizer->sanitizeUri((string) $request->getUri());
            $method = str_replace(["\r", "\n"], '', $request->getMethod());
            $reqId = $this->resolveRequestId($request);
        }

        $sanitizedContext = $this->sanitizer->sanitize($context);
        $safeMessage = $this->sanitizer->sanitizeText($message);

        $event = new SecurityEvent(
            eventType:     $type,
            severity:      $severity,
            message:       $safeMessage,
            context:       $sanitizedContext,
            ipAddress:     $ip,
            actorId:       $actorId,
            userAgent:     $ua !== null && $ua !== '' ? $ua : null,
            requestUri:    $uri !== null && $uri !== '' ? $uri : null,
            requestMethod: $method !== null && $method !== '' ? $method : null,
            requestId:     $reqId
        );

        return $this->repository->log($event);
    }

    /**
     * Logs rate limit exceeded event (429 Too Many Requests).
     */
    public function logRateLimitExceeded(string $ip, string $uri, ?string $requestId = null): int
    {
        $safeUri = $this->sanitizer->sanitizeUri($uri);
        $event = new SecurityEvent(
            eventType:     SecurityEventType::RATE_LIMIT_EXCEEDED,
            severity:      SecurityEventSeverity::MEDIUM,
            message:       "Rate limit exceeded on URI: {$safeUri}",
            context:       ['uri' => $safeUri],
            ipAddress:     str_replace(["\r", "\n"], '', $ip),
            requestUri:    $safeUri,
            requestId:     $this->sanitizeRequestId($requestId)
        );

        return $this->repository->log($event);
    }

    /**
     * Logs CSRF validation violation event (403 Forbidden).
     */
    public function logCsrfViolation(
        string  $ip,
        string  $uri,
        ?string $requestId = null,
        ?int    $actorId = null
    ): int {
        $safeUri = $this->sanitizer->sanitizeUri($uri);
        $event = new SecurityEvent(
            eventType:     SecurityEventType::CSRF_VIOLATION,
            severity:      SecurityEventSeverity::HIGH,
            message:       "CSRF token mismatch or missing for state-modifying request to {$safeUri}",
            context:       ['uri' => $safeUri],
            ipAddress:     str_replace(["\r", "\n"], '', $ip),
            actorId:       $actorId,
            requestUri:    $safeUri,
            requestId:     $this->sanitizeRequestId($requestId)
        );

        return $this->repository->log($event);
    }

    /**
     * Logs unauthorized access attempt (401 / invalid API token).
     */
    public function logUnauthorizedAccess(string $message, ?ServerRequestInterface $request = null): int
    {
        return $this->log(
            SecurityEventType::UNAUTHORIZED_ACCESS,
            SecurityEventSeverity::MEDIUM,
            $message,
            [],
            $request
        );
    }

    /**
     * Prefers server-generated `request_id` attribute over client-supplied `X-Request-ID` header.
     */
    private function resolveRequestId(ServerRequestInterface $request): ?string
    {
        $serverReqId = $this->sanitizeRequestId($request->getAttribute('request_id'));
        if ($serverReqId !== null) {
            return $serverReqId;
        }

        return $this->sanitizeRequestId($request->getHeaderLine('X-Request-ID'));
    }

    private function sanitizeRequestId(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return preg_match(self::REQUEST_ID_PATTERN, $trimmed) === 1 ? $trimmed : null;
    }
}
