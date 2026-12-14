<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Central Outbound HTTP Client with Mandatory SSRF & DNS-Rebinding IP Pinning.
 *
 * Wraps `SsrfGuard::buildPinnedCurlOptions()` so outbound integrations share one
 * hardened transport enforcing `CURLOPT_RESOLVE`, TLS verification, zero automatic
 * redirect following, CRLF-sanitized headers, and bounded response payloads.
 *
 * @package App\Core\Security\Http
 */
final readonly class SsrfPinnedHttpClient
{
    private const int DEFAULT_TIMEOUT_SECONDS = 10;
    private const int DEFAULT_CONNECT_TIMEOUT_SECONDS = 5;
    private const int DEFAULT_MAX_RESPONSE_BYTES = 2_097_152;
    private const array ALLOWED_METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * @param bool         $allowPrivate     Permit RFC 1918 / loopback strictly for paired cluster transport.
     * @param int          $timeoutSeconds   Total request timeout in seconds.
     * @param int          $maxResponseBytes Maximum response payload size in bytes.
     * @param Closure|null $dnsResolver      Optional deterministic DNS resolver `fn(string $host): list<string>`.
     * @param Closure|null $transport        Optional deterministic HTTP transport callback for offline unit tests.
     */
    public function __construct(
        private bool $allowPrivate = false,
        private int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        private ?Closure $dnsResolver = null,
        private ?Closure $transport = null,
    ) {
    }

    /**
     * Executes an SSRF-pinned HTTP GET request.
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function get(string $url, array $headers = []): array
    {
        return $this->request('GET', $url, $headers, null);
    }

    /**
     * Executes an SSRF-pinned HTTP POST JSON request.
     *
     * @param array<string, mixed>  $payload
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function postJson(string $url, array $payload, array $headers = []): array
    {
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $mergedHeaders = array_merge([
            'Content-Type' => 'application/json; charset=UTF-8',
            'Accept'       => 'application/json',
        ], $headers);

        return $this->request('POST', $url, $mergedHeaders, $encoded);
    }

    /**
     * Executes an SSRF-pinned HTTP request and returns status, body, and normalized response headers.
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $upperMethod = strtoupper(trim($method));
        if (!in_array($upperMethod, self::ALLOWED_METHODS, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported HTTP method "%s".', $method));
        }

        $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($url, $this->allowPrivate, $this->dnsResolver);
        $formattedHeaders = $this->formatSafeHeaders($headers);

        if ($this->transport !== null) {
            /** @var array{status: int, body: string, headers?: array<string, string>} $res */
            $res = ($this->transport)($upperMethod, $url, $formattedHeaders, $body, $pinnedOptions);
            $respBody = (string) ($res['body'] ?? '');
            $this->assertResponseWithinLimit(strlen($respBody));

            return [
                'status'  => (int) ($res['status'] ?? 200),
                'body'    => $respBody,
                'headers' => is_array($res['headers'] ?? null) ? $res['headers'] : [],
            ];
        }

        return $this->executePinnedCurl($upperMethod, $url, $formattedHeaders, $body, $pinnedOptions);
    }

    /**
     * @param array<string, string> $headers
     * @return list<string>
     */
    private function formatSafeHeaders(array $headers): array
    {
        $formatted = [];
        foreach ($headers as $name => $value) {
            $cleanName = trim((string) $name);
            $cleanValue = trim((string) $value);
            if (
                $cleanName === ''
                || preg_match('/^[A-Za-z0-9-]+$/', $cleanName) !== 1
                || preg_match('/[\r\n\x00]/', $cleanValue) === 1
            ) {
                throw new InvalidArgumentException(sprintf('Invalid outbound HTTP header "%s".', $cleanName));
            }
            $formatted[] = $cleanName . ': ' . $cleanValue;
        }

        return $formatted;
    }

    /**
     * @param list<string>      $formattedHeaders
     * @param array<int, mixed> $pinnedOptions
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function executePinnedCurl(
        string $method,
        string $url,
        array $formattedHeaders,
        ?string $body,
        array $pinnedOptions,
    ): array {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new UnexpectedValueException('Failed to initialize cURL handle.');
        }

        $responseHeaders = [];
        $buffer = '';
        $maxBytes = max(1024, $this->maxResponseBytes);

        curl_setopt_array($ch, $pinnedOptions + [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $formattedHeaders,
            CURLOPT_TIMEOUT        => max(1, $this->timeoutSeconds),
            CURLOPT_CONNECTTIMEOUT => min(self::DEFAULT_CONNECT_TIMEOUT_SECONDS, max(1, $this->timeoutSeconds)),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                unset($curl);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => static function ($curl, string $chunk) use (&$buffer, $maxBytes): int {
                unset($curl);
                if (strlen($buffer) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $buffer .= $chunk;

                return strlen($chunk);
            },
        ]);

        if ($method === 'HEAD') {
            curl_setopt($ch, CURLOPT_NOBODY, true);
        } elseif ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $ok = curl_exec($ch);
        $errNo = curl_errno($ch);
        $errMsg = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($ok === false) {
            if ($errNo === CURLE_WRITE_ERROR) {
                $this->assertResponseWithinLimit($maxBytes + 1);
            }
            throw new UnexpectedValueException(sprintf('Pinned HTTP request failed (%d): %s', $errNo, $errMsg));
        }

        return ['status' => $status, 'body' => $buffer, 'headers' => $responseHeaders];
    }

    private function assertResponseWithinLimit(int $byteLength): void
    {
        if ($byteLength > max(1024, $this->maxResponseBytes)) {
            throw new UnexpectedValueException(
                sprintf('Outbound HTTP response exceeded max size limit (%d bytes).', $this->maxResponseBytes)
            );
        }
    }
}
