<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sanitizer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enterprise Input Sanitizer Contract.
 *
 * Defines unified contract for deep string, scalar, array, file, email,
 * URL, and HTML sanitization across Web, HTMX, and REST API layers.
 *
 * @package App\Core\Security\Sanitizer
 */
interface InputSanitizerInterface
{
    /**
     * Sanitizes a string: strips null bytes, normalizes UTF-8, and removes control characters.
     *
     * @param string|null $value            Raw untrusted input string.
     * @param bool        $stripTags        Whether to strip all HTML tags.
     * @param bool        $trim             Whether to trim leading/trailing whitespace.
     * @param bool        $preserveNewlines Whether newline (\n, \r) characters are preserved.
     * @return string Sanitized and safe string.
     */
    public function cleanString(
        ?string $value,
        bool $stripTags = false,
        bool $trim = true,
        bool $preserveNewlines = true
    ): string;

    /**
     * Deep-sanitizes an array recursively.
     *
     * @param array<string|int, mixed> $data      Raw untrusted data array.
     * @param bool                     $stripTags Whether to strip HTML tags from string values.
     * @return array<string|int, mixed> Recursively sanitized array.
     */
    public function cleanArray(array $data, bool $stripTags = false): array;

    /**
     * Sanitizes request query parameters.
     *
     * @param array<string, mixed> $params Raw query parameters map.
     * @return array<string, mixed> Cleaned query parameters.
     */
    public function cleanQueryParams(array $params): array;

    /**
     * Sanitizes request parsed body payload.
     *
     * @param mixed $body Raw parsed body (array, object, or null).
     * @return mixed Cleaned body payload.
     */
    public function cleanParsedBody(mixed $body): mixed;

    /**
     * Sanitizes an uploaded client filename, removing path traversal, control chars, and null bytes.
     *
     * @param string $filename Original filename.
     * @param string $fallback Fallback name if cleaned string is empty.
     * @return string Safe basename.
     */
    public function cleanFilename(string $filename, string $fallback = 'file'): string;

    /**
     * Sanitizes an email address, lowercasing, trimming, and stripping invalid characters.
     *
     * @param string|null $email Raw email address.
     * @return string Sanitized email or empty string if invalid.
     */
    public function cleanEmail(?string $email): string;

    /**
     * Sanitizes a URL, ensuring safe scheme and stripping control characters and CRLF injection.
     *
     * @param string|null $url              Candidate URL string.
     * @param bool        $requireRelative  Whether only internal relative paths are permitted.
     * @param string|null $fallback         Fallback URL if invalid.
     * @return string|null Safe URL string or fallback.
     */
    public function cleanUrl(?string $url, bool $requireRelative = false, ?string $fallback = null): ?string;

    /**
     * Validates and normalizes internal redirect paths against open redirects.
     *
     * @param string $path     Candidate redirect path.
     * @param string $fallback Default fallback path.
     * @return string Safe internal redirect path.
     */
    public function cleanRedirectPath(string $path, string $fallback = '/dashboard'): string;

    /**
     * Sanitizes a database identifier (table name, column name, or sort field).
     *
     * @param string $identifier Candidate identifier string.
     * @return string Alphanumeric and underscore identifier only.
     */
    public function cleanIdentifier(string $identifier): string;

    /**
     * Sanitizes a scalar or null value.
     *
     * @param mixed $value Raw scalar value.
     * @return mixed Sanitized scalar.
     */
    public function cleanScalar(mixed $value): mixed;

    /**
     * Sanitizes untrusted rich-text HTML via Symfony HTML Sanitizer engine.
     *
     * @param string $html Untrusted HTML string.
     * @return string Safe semantic HTML.
     */
    public function cleanHtml(string $html): string;
}
