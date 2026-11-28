<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * API Request Log Detail Value Object.
 *
 * Stores sanitized request/response headers, bodies, and exception traces for deep diagnostics (OWASP / NIST AU-3).
 *
 * @package App\Core\Api\Domain\Model
 */
final readonly class ApiLogDetail
{
    /**
     * ApiLogDetail constructor.
     *
     * @param string      $requestId        Correlation / trace ID.
     * @param string|null $requestHeaders   Sanitized request headers JSON.
     * @param string|null $requestPayload   Sanitized request body JSON.
     * @param string|null $responseHeaders  Response headers JSON.
     * @param string|null $responsePayload  Response body preview JSON.
     * @param string|null $exceptionClass   Exception class name if thrown.
     * @param string|null $exceptionMessage Exception message text.
     * @param string|null $exceptionTrace   Formatted stack trace text.
     */
    public function __construct(
        public string  $requestId,
        public ?string $requestHeaders = null,
        public ?string $requestPayload = null,
        public ?string $responseHeaders = null,
        public ?string $responsePayload = null,
        public ?string $exceptionClass = null,
        public ?string $exceptionMessage = null,
        public ?string $exceptionTrace = null,
    ) {
    }
}
