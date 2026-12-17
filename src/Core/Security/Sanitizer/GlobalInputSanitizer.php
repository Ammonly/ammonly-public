<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sanitizer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SafeRedirectPathNormalizer;
use OverflowException;

/**
 * Enterprise Global Input Sanitizer.
 *
 * Implements strict OWASP Top 10 input defense: neutralizes null-bytes,
 * normalizes UTF-8 encoding, strips dangerous control characters,
 * normalizes filenames, and sanitizes rich-text and redirect targets.
 *
 * @package App\Core\Security\Sanitizer
 */
final class GlobalInputSanitizer implements InputSanitizerInterface
{
    public const int MAX_RECURSION_DEPTH = 32;
    private const int MAX_IDENTIFIER_LENGTH = 64;
    private const int MAX_FILENAME_LENGTH = 255;
    private const string REGEX_CONTROL_CHARS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u';
    private const string REGEX_CONTROL_ALL = '/[\x00-\x1F\x7F]/u';
    private const string REGEX_DANGEROUS_PROTOCOLS = '#^(?:javascript|data|vbscript|file):#i';

    /** @var list<string> Field keys whose exact leading/trailing whitespace must be preserved. */
    private const array UNTRIMMED_SECRET_KEYS = [
        'password',
        'current_password',
        'new_password',
        'old_password',
        'password_confirm',
        'password_confirmation',
        'confirm_password',
        'client_secret',
        'api_secret',
        'secret_key',
        'private_key',
        'passphrase',
    ];

    /** {@inheritdoc} */
    public function cleanString(
        ?string $value,
        bool $stripTags = false,
        bool $trim = true,
        bool $preserveNewlines = true
    ): string {
        return self::sanitizeString($value, $stripTags, $trim, $preserveNewlines);
    }

    /** {@inheritdoc} */
    public function cleanArray(array $data, bool $stripTags = false): array
    {
        return self::sanitizeArray($data, $stripTags);
    }

    /** {@inheritdoc} */
    public function cleanQueryParams(array $params): array
    {
        return self::sanitizeQueryParams($params);
    }

    /** {@inheritdoc} */
    public function cleanParsedBody(mixed $body): mixed
    {
        return self::sanitizeParsedBody($body);
    }

    /** {@inheritdoc} */
    public function cleanFilename(string $filename, string $fallback = 'file'): string
    {
        return self::sanitizeFilename($filename, $fallback);
    }

    /** {@inheritdoc} */
    public function cleanEmail(?string $email): string
    {
        return self::sanitizeEmail($email);
    }

    /** {@inheritdoc} */
    public function cleanUrl(?string $url, bool $requireRelative = false, ?string $fallback = null): ?string
    {
        return self::sanitizeUrl($url, $requireRelative, $fallback);
    }

    /** {@inheritdoc} */
    public function cleanRedirectPath(string $path, string $fallback = '/dashboard'): string
    {
        return SafeRedirectPathNormalizer::normalize($path, $fallback);
    }

    /** {@inheritdoc} */
    public function cleanIdentifier(string $identifier): string
    {
        return self::sanitizeIdentifier($identifier);
    }

    /** {@inheritdoc} */
    public function cleanScalar(mixed $value): mixed
    {
        return self::sanitizeScalar($value);
    }

    /** {@inheritdoc} */
    public function cleanHtml(string $html): string
    {
        return HtmlSanitizerService::sanitizeRichText($html);
    }

    /**
     * Static helper for deep string sanitization.
     */
    public static function sanitizeString(
        ?string $value,
        bool $stripTags = false,
        bool $trim = true,
        bool $preserveNewlines = true
    ): string {
        if ($value === null || $value === '') {
            return '';
        }

        $clean = str_replace(["\0", "\x00"], '', $value);
        if (!mb_check_encoding($clean, 'UTF-8')) {
            $clean = (string) mb_convert_encoding($clean, 'UTF-8', 'UTF-8');
        }

        $pattern = $preserveNewlines ? self::REGEX_CONTROL_CHARS : self::REGEX_CONTROL_ALL;
        $clean = (string) preg_replace($pattern, '', $clean);

        if ($stripTags) {
            $clean = strip_tags($clean);
        }

        return $trim ? trim($clean) : $clean;
    }

    /**
     * Static helper for recursive array sanitization.
     *
     * @param array<string|int, mixed> $data Raw array.
     * @param bool $stripTags Whether to strip tags from strings.
     * @param int $depth Current recursion depth.
     * @return array<string|int, mixed>
     * @throws OverflowException When input array nesting reaches or exceeds MAX_RECURSION_DEPTH.
     */
    public static function sanitizeArray(array $data, bool $stripTags = false, int $depth = 0): array
    {
        if ($depth >= self::MAX_RECURSION_DEPTH) {
            throw new OverflowException(
                sprintf('Input payload exceeds maximum allowed nesting depth of %d.', self::MAX_RECURSION_DEPTH)
            );
        }

        $result = [];
        foreach ($data as $key => $value) {
            $cleanKey = is_string($key) ? self::sanitizeString($key, true, true, false) : $key;
            $isSecretKey = is_string($cleanKey)
                && in_array(strtolower($cleanKey), self::UNTRIMMED_SECRET_KEYS, true);
            if (is_array($value)) {
                $result[$cleanKey] = self::sanitizeArray($value, $stripTags, $depth + 1);
            } elseif (is_string($value)) {
                $result[$cleanKey] = self::sanitizeString(
                    $value,
                    $isSecretKey ? false : $stripTags,
                    !$isSecretKey,
                    true
                );
            } else {
                $result[$cleanKey] = self::sanitizeScalar($value);
            }
        }

        return $result;
    }

    /**
     * Sanitizes query parameters map.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function sanitizeQueryParams(array $params): array
    {
        return self::sanitizeArray($params, false);
    }

    /**
     * Sanitizes parsed request body payload.
     */
    public static function sanitizeParsedBody(mixed $body): mixed
    {
        return match (true) {
            is_array($body)  => self::sanitizeArray($body, false),
            is_object($body) => (object) self::sanitizeArray((array) $body, false),
            is_string($body) => self::sanitizeString($body, false, true, true),
            default          => self::sanitizeScalar($body),
        };
    }

    /**
     * Sanitizes uploaded client filename preventing directory traversal and null-byte injection.
     */
    public static function sanitizeFilename(string $filename, string $fallback = 'file'): string
    {
        $withoutNull = str_replace(["\0", "\x00"], '', $filename);
        $normalizedSlashes = str_replace('\\', '/', $withoutNull);
        $base = basename($normalizedSlashes);
        $clean = (string) preg_replace('/[^\p{L}\p{N}._\- ]/u', '_', $base);
        $clean = trim((string) preg_replace('/\.{2,}/', '.', $clean));

        if ($clean === '' || $clean === '.' || $clean === '..') {
            return $fallback;
        }

        if (mb_strlen($clean, 'UTF-8') > self::MAX_FILENAME_LENGTH) {
            $ext = pathinfo($clean, PATHINFO_EXTENSION);
            $name = pathinfo($clean, PATHINFO_FILENAME);
            $extSuffix = $ext !== '' ? '.' . $ext : '';
            $limit = self::MAX_FILENAME_LENGTH - mb_strlen($extSuffix, 'UTF-8');
            if ($limit <= 0) {
                $clean = mb_substr($clean, 0, self::MAX_FILENAME_LENGTH, 'UTF-8');
            } else {
                $clean = mb_substr($name, 0, $limit, 'UTF-8') . $extSuffix;
            }
        }

        return $clean;
    }

    /**
     * Sanitizes email address.
     */
    public static function sanitizeEmail(?string $email): string
    {
        if ($email === null) {
            return '';
        }

        $trimmed = mb_strtolower(trim(str_replace(["\0", "\r", "\n"], '', $email)));
        $sanitized = filter_var($trimmed, FILTER_SANITIZE_EMAIL);

        return is_string($sanitized) ? $sanitized : '';
    }

    private const array ALLOWED_URL_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /**
     * Sanitizes candidate URL string against malicious schemes and CRLF splitting.
     */
    public static function sanitizeUrl(?string $url, bool $requireRelative = false, ?string $fallback = null): ?string
    {
        $clean = $url !== null ? trim(str_replace(["\0", "\r", "\n"], '', $url)) : '';
        if ($clean === '' || preg_match(self::REGEX_DANGEROUS_PROTOCOLS, $clean) === 1) {
            return $fallback;
        }

        if (!$requireRelative && filter_var($clean, FILTER_VALIDATE_URL) !== false) {
            $scheme = strtolower((string) parse_url($clean, PHP_URL_SCHEME));
            return in_array($scheme, self::ALLOWED_URL_SCHEMES, true) ? $clean : $fallback;
        }

        return SafeRedirectPathNormalizer::isSafe($clean) ? $clean : $fallback;
    }

    /**
     * Sanitizes database or machine identifier (columns, tables, sort keys).
     */
    public static function sanitizeIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier);
        if (preg_match('/^\w+/', $trimmed, $matches) === 1) {
            return mb_substr($matches[0], 0, self::MAX_IDENTIFIER_LENGTH);
        }

        return '';
    }

    /**
     * Sanitizes scalar value.
     */
    public static function sanitizeScalar(mixed $value): mixed
    {
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }
        if (is_string($value)) {
            return self::sanitizeString($value);
        }

        return null;
    }
}
