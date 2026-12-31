<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * OWASP-compliant sensitive payload & header sanitizer for API logging.
 *
 * Masks credentials, bearer tokens, cookies, PII, and financial keys from logs
 * adhering to OWASP ASVS V7.1 & NIST SP 800-92 standards.
 *
 * @package App\Core\Api\Domain\Service
 */
final class PayloadSanitizer
{
    /** @var list<string> Sensitive header names to sanitize (lowercase). */
    private const array SENSITIVE_HEADERS = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
        'x-api-secret',
        'x-client-secret',
        'x-auth-token',
        'x-csrf-token',
        'x-actor-token',
        'x-sudo-token',
        'x-signature',
        'x-order-token',
        'x-chat-thread-token',
        'x-webhook-signature',
        'x-hub-signature',
        'x-hub-signature-256',
        'php-auth-pw',
    ];

    /** @var list<string> Header name substrings that trigger automatic redaction. */
    private const array SENSITIVE_HEADER_PATTERNS = [
        'secret',
        'token',
        'signature',
        'api-key',
        'apikey',
        'password',
        'passwd',
    ];

    /** @var list<string> Sensitive parameter / field key patterns (lowercase). */
    private const array SENSITIVE_KEYS = [
        'password',
        'passwd',
        'current_password',
        'new_password',
        'confirm_password',
        'token',
        'access_token',
        'refresh_token',
        'api_token',
        'api_key',
        'apikey',
        'secret',
        'client_secret',
        'private_key',
        'totp_code',
        'mfa_code',
        'recovery_code',
        'otp',
        'samlresponse',
        'id_token',
        'assertion',
        'credential',
        'session_id',
        'pin',
        'cvv',
        'credit_card',
        'card_number',
        'pan',
        'pesel',
        'ssn',
    ];

    /** @var int Maximum characters stored for a payload string before truncation (64 KB). */
    public const int MAX_PAYLOAD_BYTES = 65536;

    /**
     * Sanitizes an associative array of HTTP headers for logging.
     *
     * @param array<string, list<string>|string> $headers Raw HTTP headers.
     * @return array<string, string> Sanitized header map.
     */
    public function sanitizeHeaders(array $headers): array
    {
        $sanitized = [];
        foreach ($headers as $name => $values) {
            $lowerName = strtolower($name);
            $joinedValue = is_array($values) ? implode(', ', $values) : (string) $values;

            if ($this->isSensitiveHeaderName($lowerName)) {
                $sanitized[$name] = $this->maskHeaderValue($lowerName, $joinedValue);
            } else {
                $sanitized[$name] = $joinedValue;
            }
        }

        return $sanitized;
    }

    private function isSensitiveHeaderName(string $lowerName): bool
    {
        return in_array($lowerName, self::SENSITIVE_HEADERS, true)
            || array_any(
                self::SENSITIVE_HEADER_PATTERNS,
                static fn(string $pattern): bool => str_contains($lowerName, $pattern)
            );
    }

    /**
     * Sanitizes a raw string or decoded array payload (JSON/form-data).
     *
     * @param mixed $payload Raw payload string or array.
     * @return string Sanitized JSON or truncated string safe for logging.
     */
    public function sanitizePayload(mixed $payload): string
    {
        if ($payload === null || $payload === '') {
            return '';
        }

        if (is_array($payload)) {
            return $this->sanitizeArrayToJson($payload);
        }

        return $this->sanitizeScalarPayload($payload);
    }

    /**
     * Sanitizes scalar, JSON, or URL-encoded form string payload.
     */
    private function sanitizeScalarPayload(mixed $payload): string
    {
        if (!is_string($payload)) {
            return $this->truncate((string) json_encode($payload));
        }

        $trimmed = trim($payload);
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $this->sanitizeArrayToJson($decoded);
        }

        $formParams = [];
        if (preg_match('/^[\w\-\[\].%+]+=/', $trimmed) === 1) {
            parse_str($trimmed, $formParams);
        }

        return $formParams !== [] ? $this->sanitizeArrayToJson($formParams) : $this->truncate($trimmed);
    }

    /**
     * Masks sensitive array keys and encodes to JSON with truncation.
     *
     * @param array<string|int, mixed> $payload
     */
    private function sanitizeArrayToJson(array $payload): string
    {
        $sanitizedArray = $this->sanitizeArray($payload);
        $json = (string) json_encode($sanitizedArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->truncate($json);
    }

    /**
     * Recursively masks sensitive keys in an array.
     *
     * @param array<string|int, mixed> $data Input array.
     * @return array<string|int, mixed> Redacted array.
     */
    private function sanitizeArray(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $isSensitive = is_string($key) && $this->isSensitiveKey($key);

            if ($isSensitive) {
                $result[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $result[$key] = $this->sanitizeArray($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Checks whether a field name matches sensitive key patterns.
     *
     * @param string $key Field key name.
     * @return bool True if sensitive.
     */
    private function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        return array_any(
            self::SENSITIVE_KEYS,
            static fn(string $sensitive): bool => $lower === $sensitive || str_contains($lower, $sensitive)
        );
    }

    /**
     * Masks specific sensitive header values (e.g. partial Bearer tokens).
     *
     * @param string $lowerName Lowercase header name.
     * @param string $value     Header value.
     * @return string Masked header value.
     */
    private function maskHeaderValue(string $lowerName, string $value): string
    {
        if ($lowerName === 'authorization' && str_starts_with(strtolower($value), 'bearer ')) {
            $token = substr($value, 7);
            $len = strlen($token);
            if ($len > 8) {
                return 'Bearer ' . substr($token, 0, 4) . '...' . substr($token, -4);
            }
            return 'Bearer [REDACTED]';
        }

        return '[REDACTED]';
    }

    /**
     * Truncates string to maximum allowed log storage size.
     *
     * @param string $value Input string.
     * @return string Truncated string if over limit.
     */
    private function truncate(string $value): string
    {
        if (strlen($value) > self::MAX_PAYLOAD_BYTES) {
            return substr($value, 0, self::MAX_PAYLOAD_BYTES) . "\n... [TRUNCATED " . strlen($value) . " bytes]";
        }

        return $value;
    }

    /**
     * Sanitizes query parameters in a URI string by masking sensitive keys.
     *
     * @param string $uri Full or relative URI.
     * @return string Sanitized URI string.
     */
    public function sanitizeUri(string $uri): string
    {
        $parts = explode('?', $uri, 2);
        if (count($parts) < 2 || $parts[1] === '') {
            return $uri;
        }

        parse_str($parts[1], $queryParams);
        if (empty($queryParams)) {
            return $uri;
        }

        $sanitizedParams = $this->sanitizeArray($queryParams);
        return $parts[0] . '?' . http_build_query($sanitizedParams);
    }
}
