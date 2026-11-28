<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * API Request Logging Modes.
 *
 * Defines the detail level for logging API requests (OWASP / NIST AU-3).
 * - STANDARD: Logs only request metadata (fastest, lowest storage).
 * - FULL: Always logs metadata, sanitized headers, and payloads.
 * - SMART_HYBRID: Logs metadata for normal requests, automatically captures full dump on error (>=400) or slow.
 *
 * @package App\Core\Api\Domain\Model
 */
enum ApiLoggingMode: string
{
    case STANDARD = 'standard';
    case FULL = 'full';
    case SMART_HYBRID = 'smart_hybrid';

    /**
     * Determines whether full payload dump should be captured for a given request result.
     *
     * @param int   $statusCode Response HTTP status code.
     * @param float $durationMs Request execution time in milliseconds.
     * @param float $slowThresholdMs Threshold above which request is considered slow.
     * @return bool True if full payload dump should be recorded.
     */
    public function shouldCapturePayload(int $statusCode, float $durationMs, float $slowThresholdMs = 500.0): bool
    {
        return match ($this) {
            self::FULL => true,
            self::STANDARD => false,
            self::SMART_HYBRID => $statusCode >= 400 || $statusCode === 0 || $durationMs >= $slowThresholdMs,
        };
    }
}
