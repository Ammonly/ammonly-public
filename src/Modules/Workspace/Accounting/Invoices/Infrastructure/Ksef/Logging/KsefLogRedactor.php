<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Logging;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Scrubs tokens, symmetric AES keys, private keys, and credentials from KSeF 2.0 telemetry before DB persistence.
 */
final readonly class KsefLogRedactor
{
    private const array SENSITIVE_KEY_FRAGMENTS = [
        'token',
        'secret',
        'password',
        'authorization',
        'api_key',
        'apikey',
        'private_key',
        'privatekey',
        'symmetrickey',
        'aes_key',
        'passphrase',
    ];

    /**
     * Recursively redacts sensitive fields from telemetry metadata.
     *
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public function redactArray(array $metadata): array
    {
        $sanitized = [];
        foreach ($metadata as $key => $value) {
            $keyStr = (string) $key;
            if ($this->isSensitiveKey($keyStr)) {
                $sanitized[$keyStr] = '[REDACTED]';
                continue;
            }
            if (is_array($value)) {
                $sanitized[$keyStr] = $this->redactArray($value);
                continue;
            }
            if (is_string($value)) {
                $sanitized[$keyStr] = $this->redactInlineBearerOrPem($value);
                continue;
            }
            $sanitized[$keyStr] = $value;
        }

        return $sanitized;
    }

    /**
     * Extracts a clean human-readable diagnostic summary from a KSeF 2.0 problem+json or exception payload.
     *
     * @param array<string, mixed> $responseBody
     * @return array{code: string|null, message: string}
     */
    public function extractProblemDetails(array $responseBody, int $httpStatus): array
    {
        $excList = $responseBody['exception']['exceptionDetailList'] ?? null;
        if (is_array($excList) && isset($excList[0]) && is_array($excList[0])) {
            $first = $excList[0];
            $code = isset($first['exceptionCode']) ? (string) $first['exceptionCode'] : null;
            $desc = (string) ($first['exceptionDescription'] ?? 'KSeF validation exception');

            return ['code' => $code, 'message' => $this->redactInlineBearerOrPem($desc)];
        }

        $title = (string) ($responseBody['title'] ?? $responseBody['detail'] ?? ('HTTP ' . $httpStatus));
        $code = isset($responseBody['type']) ? (string) $responseBody['type'] : null;

        return ['code' => $code, 'message' => $this->redactInlineBearerOrPem($title)];
    }

    private function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (str_contains($lower, $fragment)) {
                return true;
            }
        }

        return false;
    }

    public function redactInlineBearerOrPem(string $text): string
    {
        $maskedBearer = (string) preg_replace('/Bearer\s+[a-z0-9\-._~+\/]+=*/i', 'Bearer [REDACTED]', $text);

        return (string) preg_replace(
            '/-----BEGIN [^-]+-----[\s\S]*?-----END [^-]+-----/',
            '[REDACTED_PEM_KEY]',
            $maskedBearer
        );
    }
}
