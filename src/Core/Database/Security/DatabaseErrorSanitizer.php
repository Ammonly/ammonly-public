<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Error\CentralErrorHandler;
use PDOException;
use Throwable;

/**
 * Enterprise Database & Internal Error Sanitizer.
 *
 * Masks internal database exception messages, SQL queries, and filesystem paths
 * to prevent Information Disclosure and Error-Based SQL Injection reconnaissance.
 *
 * @package App\Core\Database\Security
 */
final readonly class DatabaseErrorSanitizer
{
    private const string GENERIC_DB_MESSAGE = 'A database query error occurred.';
    private const string GENERIC_INTERNAL_MESSAGE = 'An internal server error occurred.';

    /**
     * Sanitizes an exception message for public/client consumption.
     *
     * @param Throwable   $throwable       Caught exception.
     * @param string|null $fallbackMessage Optional custom fallback message for database errors.
     * @return string Safe user-facing message.
     */
    public static function sanitizeMessage(Throwable $throwable, ?string $fallbackMessage = null): string
    {
        if ($throwable instanceof PDOException) {
            return $fallbackMessage ?? self::GENERIC_DB_MESSAGE;
        }

        return self::sanitizeString($throwable->getMessage());
    }

    /**
     * Masks unhandled HTTP 500 server exceptions when debug mode is disabled so internal runtime details never leak.
     */
    public static function sanitizeServerException(Throwable $throwable): string
    {
        if ($throwable instanceof PDOException || self::containsSqlLeak($throwable->getMessage())) {
            return self::GENERIC_DB_MESSAGE;
        }

        return self::GENERIC_INTERNAL_MESSAGE;
    }

    /**
     * Sanitizes a raw error string for public/client consumption.
     *
     * @param string $message Raw error message.
     * @return string Safe user-facing message.
     */
    public static function sanitizeString(string $message): string
    {
        if (self::containsSqlLeak($message)) {
            return self::GENERIC_DB_MESSAGE;
        }

        if (!CentralErrorHandler::isDebugMode() && self::containsInternalPathOrTrace($message)) {
            return self::GENERIC_INTERNAL_MESSAGE;
        }

        return $message;
    }

    /**
     * Checks whether an error message leaks SQL state codes, engine errors, or raw SQL statements.
     */
    private static function containsSqlLeak(string $message): bool
    {
        if (str_contains($message, 'SQLSTATE')) {
            return true;
        }

        $sqlKeywordLeak = preg_match('/\b(?:SELECT\s+.+\s+FROM|UPDATE\s+\S+\s+SET)\b/i', $message) === 1
            || preg_match('/\b(?:INSERT\s+INTO|DELETE\s+FROM|DROP\s+TABLE|ALTER\s+TABLE)\b/i', $message) === 1;
        $engineErrorLeak = preg_match(
            '/\b(?:Unknown\s+(?:column|table|database)|Duplicate\s+entry|Table\s+.+\s+doesn\'t\s+exist'
            . '|Integrity\s+constraint\s+violation|Cannot\s+(?:add|delete)\s+or\s+update\s+a\s+(?:child|parent)\s+row'
            . '|You\s+have\s+an\s+error\s+in\s+your\s+SQL\s+syntax|Data\s+too\s+long\s+for\s+column'
            . '|Lock\s+wait\s+timeout\s+exceeded|Deadlock\s+found|Access\s+denied\s+for\s+user)\b/i',
            $message
        ) === 1;

        return $sqlKeywordLeak || $engineErrorLeak;
    }

    /**
     * Checks whether an error message leaks internal filesystem paths or stack traces.
     */
    private static function containsInternalPathOrTrace(string $message): bool
    {
        if (str_contains($message, 'Stack trace:')) {
            return true;
        }

        $phpPathLeak = preg_match(
            '/(\/[\w\-.]+\/[\w\-.]+\.php|[a-zA-Z]:\\\\[^:]+\\\\[^:]+\.php)/',
            $message
        ) === 1;
        $fsPathLeak = preg_match(
            '/(?:^|[\s"\'(\[:])(?:\/(?:var|srv|etc|opt|home|tmp|root|usr|proc|storage|app)\/|[a-z]:\\\\[^\s"\']+)/i',
            $message
        ) === 1;

        return $phpPathLeak || $fsPathLeak;
    }

    /**
     * Creates an API error payload with correlation ID for database exceptions.
     *
     * @param Throwable $throwable Caught exception.
     * @param string|null $correlationId Optional request correlation identifier.
     * @return array{success: false, error: string, correlation_id?: string}
     */
    public static function createErrorPayload(Throwable $throwable, ?string $correlationId = null): array
    {
        $payload = [
            'success' => false,
            'error'   => self::sanitizeMessage($throwable),
        ];

        if ($correlationId !== null && $correlationId !== '') {
            $payload['correlation_id'] = $correlationId;
        }

        return $payload;
    }
}
