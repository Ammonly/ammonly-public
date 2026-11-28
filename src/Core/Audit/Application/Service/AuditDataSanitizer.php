<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Audit Data Sanitizer and Sensitive Data Masker.
 *
 * Implements OWASP ASVS V7.1 / V8.1 controls using word-boundary token matching so benign fields
 * (e.g. `shipping_address`, `author_id`, `compass`) remain intact while passwords, MFA/TOTP secrets,
 * CSRF tokens, cookies, Basic/Bearer credentials, JSON arrays, URIs, and stack traces are redacted.
 *
 * @package App\Core\Audit\Application\Service
 */
final class AuditDataSanitizer
{
    /** Redaction placeholder constant. */
    public const string REDACTED_PLACEHOLDER = '[REDACTED]';

    /** @var list<string> Exact lowercase tokens that identify sensitive field keys. */
    private const array SENSITIVE_TOKENS = [
        'password',
        'passwd',
        'pass',
        'pwd',
        'passphrase',
        'secret',
        'secrets',
        'token',
        'tokens',
        'auth',
        'authorization',
        'bearer',
        'cookie',
        'cookies',
        'csrf',
        'xsrf',
        'totp',
        'hotp',
        'otp',
        'cvv',
        'cvc',
        'cvv2',
        'ssn',
        'pesel',
        'pin',
        'salt',
        'credential',
        'credentials',
        'apikey',
        'jwt',
    ];

    /** @var list<string> Exact underscore-joined compound phrases that identify sensitive field keys. */
    private const array SENSITIVE_COMPOUNDS = [
        'api_key',
        'api_keys',
        'key_hash',
        'private_key',
        'signing_key',
        'encryption_key',
        'master_key',
        'app_key',
        'access_key',
        'credit_card',
        'card_number',
        'session_id',
        'phpsessid',
        'mfa_secret',
        'mfa_code',
        'mfa_seed',
        'mfa_key',
        'mfa_recovery',
        'mfa_backup',
        'recovery_code',
        'recovery_codes',
        'backup_code',
        'backup_codes',
        'auth_pw',
        'php_auth_pw',
        'set_cookie',
    ];

    /** @var list<string> Extra query parameter tokens redacted exclusively inside URIs. */
    private const array EXTRA_URI_SENSITIVE_TOKENS = [
        'key',
        'sig',
        'signature',
        'code',
    ];

    /**
     * Recursively sanitizes an array (object map or list), redacting sensitive fields and values.
     *
     * @param array<int|string, mixed> $data Data to sanitize.
     * @return array<int|string, mixed> Sanitized data with secrets masked.
     */
    public function sanitize(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $sanitized[$key] = self::REDACTED_PLACEHOLDER;
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitize($value);
            } elseif (is_string($value)) {
                $sanitized[$key] = $this->sanitizeStringValue($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    /**
     * Checks if a field key matches sensitive tokens or bounded compound phrases.
     */
    public function isSensitiveKey(string $key): bool
    {
        $tokens = $this->tokenizeKey($key);
        if ($tokens === []) {
            return false;
        }

        if (array_any($tokens, static fn(string $t): bool => in_array($t, self::SENSITIVE_TOKENS, true))) {
            return true;
        }

        $normalized = '_' . implode('_', $tokens) . '_';

        return array_any(
            self::SENSITIVE_COMPOUNDS,
            static fn(string $compound): bool => str_contains($normalized, '_' . $compound . '_')
        );
    }

    /**
     * Sanitizes a URI by stripping CRLF characters, redacting authority credentials,
     * and masking sensitive query/fragment parameters.
     */
    public function sanitizeUri(string $uri): string
    {
        $clean = str_replace(["\r", "\n"], '', $uri);
        $clean = (string) preg_replace(
            '#^([a-zA-Z][a-zA-Z0-9+.-]*://)([^/@\s]+)@#',
            '$1' . self::REDACTED_PLACEHOLDER . '@',
            $clean
        );

        $fragmentParts = explode('#', $clean, 2);
        $baseAndQuery = $fragmentParts[0];
        $fragment = $fragmentParts[1] ?? null;

        $queryParts = explode('?', $baseAndQuery, 2);
        $result = $queryParts[0];
        if (isset($queryParts[1]) && $queryParts[1] !== '') {
            $result .= '?' . $this->sanitizeQueryString($queryParts[1]);
        }
        if ($fragment !== null && $fragment !== '') {
            $result .= '#' . (str_contains($fragment, '=') ? $this->sanitizeQueryString($fragment) : $fragment);
        }

        return $result;
    }

    /**
     * Sanitizes free-form log messages or stack traces against inline credential, token, and DSN leaks.
     */
    public function sanitizeText(string $text): string
    {
        $result = (string) preg_replace(
            '/\bBearer\s+[a-z0-9._~+\/-]+=*/i',
            'Bearer ' . self::REDACTED_PLACEHOLDER,
            $text
        );
        $result = (string) preg_replace(
            '/\bBasic\s+[a-z0-9+\/=_-]+/i',
            'Basic ' . self::REDACTED_PLACEHOLDER,
            $result
        );
        $result = (string) preg_replace(
            '#\b([a-zA-Z][a-zA-Z0-9+.-]*://)([^/\s:@]+:[^/\s@]+)@#',
            '$1' . self::REDACTED_PLACEHOLDER . '@',
            $result
        );

        return (string) preg_replace(
            '/\b(password|passwd|pass|pwd|secret|token|api_key|apikey|access_token|refresh_token'
            . '|client_secret|authorization|cookie|csrf|totp_secret|mfa_secret|recovery_code|private_key)'
            . '(\s*[:=]\s*)(?!(?:Bearer|Basic)\s+\[REDACTED\])(?:\'[^\']*\'|"[^"]*"|[^\s,&;)\]}]+)/i',
            '$1$2' . self::REDACTED_PLACEHOLDER,
            $result
        );
    }

    /**
     * Splits a field key (`snake_case`, `kebab-case`, `camelCase`, `dot.case`) into lowercase tokens.
     *
     * @return list<string>
     */
    private function tokenizeKey(string $key): array
    {
        $expanded = (string) preg_replace('/([a-z0-9])([A-Z])|([A-Z]+)([A-Z][a-z])/', '$1$3_$2$4', $key);
        $parts = preg_split('/[^a-zA-Z0-9]+/', strtolower($expanded), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($parts) ? $parts : [];
    }

    private function sanitizeStringValue(string $value): string
    {
        if (preg_match('/^\s*bearer\s+\S+/i', $value) === 1) {
            return 'Bearer ' . self::REDACTED_PLACEHOLDER;
        }
        if (preg_match('/^\s*basic\s+\S+/i', $value) === 1) {
            return 'Basic ' . self::REDACTED_PLACEHOLDER;
        }

        return $this->trySanitizeJsonString(trim($value)) ?? $value;
    }

    private function trySanitizeJsonString(string $trimmed): ?string
    {
        $isJsonContainer = (str_starts_with($trimmed, '{') && str_ends_with($trimmed, '}'))
            || (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']'));
        if (!$isJsonContainer) {
            return null;
        }

        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return null;
        }

        return (string) json_encode(
            $this->sanitize($decoded),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    private function sanitizeQueryString(string $query): string
    {
        $segments = explode('&', $query);
        $sanitized = [];

        foreach ($segments as $segment) {
            if ($segment === '') {
                $sanitized[] = '';
                continue;
            }
            $pair = explode('=', $segment, 2);
            $decodedKey = urldecode($pair[0]);
            $decodedVal = isset($pair[1]) ? urldecode($pair[1]) : '';

            if ($this->isSensitiveQueryParam($decodedKey, $decodedVal)) {
                $sanitized[] = $pair[0] . '=' . self::REDACTED_PLACEHOLDER;
            } else {
                $sanitized[] = $segment;
            }
        }

        return implode('&', $sanitized);
    }

    private function isSensitiveQueryParam(string $decodedKey, string $decodedVal): bool
    {
        if ($this->isSensitiveKey($decodedKey)) {
            return true;
        }
        $tokens = $this->tokenizeKey($decodedKey);
        if (array_any($tokens, static fn(string $t): bool => in_array($t, self::EXTRA_URI_SENSITIVE_TOKENS, true))) {
            return true;
        }

        return preg_match('/^\s*(?:bearer|basic)\s+\S+/i', $decodedVal) === 1;
    }
}
