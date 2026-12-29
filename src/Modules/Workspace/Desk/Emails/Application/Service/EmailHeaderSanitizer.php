<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Email Header Injection Sanitizer & Validator (OWASP ASVS 5.2.2).
 *
 * Protects against CRLF injection, carriage return, and newline smuggling in mail headers:
 * - From / To / Cc / Bcc addresses
 * - Subject and Reply-To headers
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
final readonly class EmailHeaderSanitizer
{
    /**
     * Validates that an email header string contains no carriage returns, newlines, or control chars.
     *
     * @param string $value Header value to inspect.
     * @param string $headerName Context header name for exception messaging.
     * @return string Validated trimmed string.
     * @throws InvalidArgumentException When CRLF or illegal control character is detected.
     */
    public static function assertSafeHeader(string $value, string $headerName = 'Header'): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException(
                sprintf('Potential email header injection (CRLF) detected in %s.', $headerName)
            );
        }

        return trim($value);
    }

    /**
     * Strips any CRLF or illegal control characters from an input string.
     *
     * @param string $value Raw string.
     * @return string Sanitized single-line string.
     */
    public static function sanitizeHeader(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
    }
}
