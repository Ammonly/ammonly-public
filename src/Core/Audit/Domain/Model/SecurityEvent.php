<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Security Audit Event Value Object.
 *
 * Encapsulates an audited security incident or event (NIST SP 800-53 AU-3 / OWASP ASVS V7.3).
 *
 * @package App\Core\Audit\Domain\Model
 */
final readonly class SecurityEvent
{
    /**
     * SecurityEvent constructor.
     *
     * @param SecurityEventType      $eventType     Classified event type.
     * @param SecurityEventSeverity  $severity      Severity level.
     * @param string                 $message       Human-readable event summary.
     * @param array<string, mixed>   $context       Sanitized context data.
     * @param string                 $ipAddress     Client IP address.
     * @param int|null               $actorId       Optional actor user ID.
     * @param string|null            $userAgent     Optional client user agent string.
     * @param string|null            $requestUri    Optional request URI.
     * @param string|null            $requestMethod Optional HTTP request method.
     * @param string|null            $requestId     Optional request correlation UUID.
     * @param int|null               $id            Database ID if persisted.
     * @param string|null            $createdAt     ISO-8601 creation timestamp.
     */
    public function __construct(
        public SecurityEventType     $eventType,
        public SecurityEventSeverity $severity,
        public string                $message,
        public array                 $context = [],
        public string                $ipAddress = '127.0.0.1',
        public ?int                  $actorId = null,
        public ?string               $userAgent = null,
        public ?string               $requestUri = null,
        public ?string               $requestMethod = null,
        public ?string               $requestId = null,
        public ?int                  $id = null,
        public ?string               $createdAt = null,
    ) {
    }

    /**
     * Converts the entity into an associative array representation.
     *
     * @return array<string, mixed> Array representation of security event.
     */
    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'event_type'     => $this->eventType->value,
            'severity'       => $this->severity->value,
            'message'        => $this->message,
            'context'        => $this->context,
            'actor_id'       => $this->actorId,
            'ip_address'     => $this->ipAddress,
            'user_agent'     => $this->userAgent,
            'request_uri'    => $this->requestUri,
            'request_method' => $this->requestMethod,
            'request_id'     => $this->requestId,
            'created_at'     => $this->createdAt,
        ];
    }
}
