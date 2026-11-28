<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * API Request Log Entry Value Object.
 *
 * Immutable representation of an API request metadata record (NIST AU-3 / OWASP ASVS V7.1).
 *
 * @package App\Core\Api\Domain\Model
 */
final readonly class ApiLogEntry
{
    /**
     * ApiLogEntry constructor.
     *
     * @param string                 $requestId        Correlation / trace ID.
     * @param string                 $httpMethod       HTTP verb (GET, POST, etc.).
     * @param string                 $routePattern     Normalized route template.
     * @param string                 $requestUri       Complete request URI with query.
     * @param int                    $statusCode       HTTP response status code.
     * @param float                  $durationMs       Execution time in milliseconds.
     * @param int                    $memoryPeakBytes  Peak RAM allocated in bytes.
     * @param int                    $responseBytes    Response payload size in bytes.
     * @param string                 $ipAddress        Client remote IP address.
     * @param string                 $userAgent        Client User-Agent string.
     * @param string                 $logLevel         Severity level ('info', 'warning', 'error', 'critical').
     * @param bool                   $isSlow           Whether duration exceeded threshold.
     * @param bool                   $isError          Whether status code >= 400.
     * @param bool                   $isAborted        Whether connection was cancelled or timed out.
     * @param bool                   $hasPayloadDump   Whether detailed payload was dumped.
     * @param DateTimeImmutable      $createdAt        Timestamp of the request.
     * @param int|null               $clientInstanceId SaaS client instance ID if available.
     * @param int|null               $userId           Authenticated user ID if available.
     * @param int|null               $apiKeyId         API key ID if token-authenticated.
     * @param int|null               $id               Database primary key (null on creation).
     */
    public function __construct(
        public string            $requestId,
        public string            $httpMethod,
        public string            $routePattern,
        public string            $requestUri,
        public int               $statusCode,
        public float             $durationMs,
        public int               $memoryPeakBytes,
        public int               $responseBytes,
        public string            $ipAddress,
        public string            $userAgent = '',
        public string            $logLevel = 'info',
        public bool              $isSlow = false,
        public bool              $isError = false,
        public bool              $isAborted = false,
        public bool              $hasPayloadDump = false,
        public DateTimeImmutable $createdAt = new DateTimeImmutable(),
        public ?int              $clientInstanceId = null,
        public ?int              $userId = null,
        public ?int              $apiKeyId = null,
        public ?int              $id = null,
        public string            $apiPlane = 'user',
        public ?int              $actorTierId = null,
    ) {
    }
}
