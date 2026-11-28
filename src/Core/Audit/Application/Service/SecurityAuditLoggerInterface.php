<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Domain\Model\SecurityEventSeverity;
use App\Core\Audit\Domain\Model\SecurityEventType;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Contract for logging security audit events.
 *
 * @package App\Core\Audit\Application\Service
 */
interface SecurityAuditLoggerInterface
{
    /**
     * Records a security event with full metadata extraction.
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
        SecurityEventType $type,
        SecurityEventSeverity $severity,
        string $message,
        array $context = [],
        ?ServerRequestInterface $request = null,
        ?int $actorId = null
    ): int;

    /**
     * Logs rate-limit violation event.
     *
     * @param string $ip Remote IP address.
     * @param string $uri Request URI.
     * @param string|null $requestId Correlated request identifier.
     * @return int Persisted record ID.
     */
    public function logRateLimitExceeded(
        string $ip,
        string $uri,
        ?string $requestId = null
    ): int;

    /**
     * Logs CSRF validation violation event (403 Forbidden).
     *
     * @param string $ip Remote IP address.
     * @param string $uri Request URI.
     * @param string|null $requestId Correlated request identifier.
     * @param int|null $actorId Active user identifier.
     * @return int Persisted record ID.
     */
    public function logCsrfViolation(
        string $ip,
        string $uri,
        ?string $requestId = null,
        ?int $actorId = null
    ): int;

    /**
     * Logs unauthorized access attempt (401 / invalid API token).
     *
     * @param string $message Failure message.
     * @param ServerRequestInterface|null $request Optional server request.
     * @return int Persisted record ID.
     */
    public function logUnauthorizedAccess(
        string $message,
        ?ServerRequestInterface $request = null
    ): int;
}
