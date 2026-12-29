<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Panel\Automation\Integrations\Domain\Exception\IntegrationNetworkException;
use App\Shared\Http\SafeUriParser;
use Closure;
use InvalidArgumentException;

/**
 * OWASP ASVS v4.0.3 & NIST SP 800-53 compliant HTTP client with SSRF protection.
 *
 * Delegates IPv4/IPv6 validation, transition-range filtering, and DNS-rebinding pinning
 * (`CURLOPT_RESOLVE`, `CURLOPT_FOLLOWLOCATION => false`, `CURLOPT_PROTOCOLS`) to `SsrfGuard`.
 */
final class SsrfProtectionClient implements SsrfProtectionClientInterface
{
    private const int MAX_RESPONSE_BYTES = 5_242_880; // 5 MiB

    /**
     * @param Closure(string): list<string>|null $dnsResolver Optional deterministic DNS resolver.
     */
    public function __construct(
        private readonly ?Closure $dnsResolver = null
    ) {
    }

    /**
     * Executes GET request with SSRF validation.
     *
     * @param string                $url     Target URL.
     * @param array<string, string> $headers Request headers.
     * @param int                   $timeout Max timeout in seconds.
     * @return array{status: int, body: string}
     */
    public function get(string $url, array $headers = [], int $timeout = 3): array
    {
        return $this->request($url, 'GET', $headers, null, $timeout);
    }

    /**
     * Executes POST request with SSRF validation.
     *
     * @param string                $url     Target URL.
     * @param array<string, string> $headers Request headers.
     * @param string|null           $body    Request payload.
     * @param int                   $timeout Max timeout in seconds.
     * @return array{status: int, body: string}
     */
    public function post(string $url, array $headers = [], ?string $body = null, int $timeout = 3): array
    {
        return $this->request($url, 'POST', $headers, $body, $timeout);
    }

    /**
     * Executes an outbound HTTP request with SSRF validation, DNS pinning, and strict timeout limits.
     *
     * @param string                $url     Target API endpoint.
     * @param string                $method  HTTP method ('GET', 'POST', etc.).
     * @param array<string, string> $headers Request headers.
     * @param string|null           $body    Optional JSON or form payload.
     * @param int                   $timeout Max request timeout in seconds.
     * @return array{status: int, body: string} HTTP response status code and body.
     * @throws InvalidArgumentException If SSRF violation occurs.
     * @throws IntegrationNetworkException If network or cURL error occurs.
     */
    public function request(
        string $url,
        string $method = 'GET',
        array $headers = [],
        ?string $body = null,
        int $timeout = 3
    ): array {
        $this->assertAndResolveUrl($url);
        $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($url, false, $this->dnsResolver);

        $ch = curl_init();
        if ($ch === false) {
            throw new IntegrationNetworkException('Failed to initialize cURL handle');
        }

        $formattedHeaders = [];
        foreach ($headers as $key => $val) {
            $formattedHeaders[] = "{$key}: {$val}";
        }

        $responseBody = '';
        $sizeExceeded = false;
        curl_setopt_array($ch, $pinnedOptions + [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_HTTPHEADER     => $formattedHeaders,
            CURLOPT_TIMEOUT        => max(1, min($timeout, 10)),
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION  => static function (mixed $curl, string $chunk) use (
                &$responseBody,
                &$sizeExceeded
            ): int {
                $len = $curl !== false ? strlen($chunk) : 0;
                if (strlen($responseBody) + $len > self::MAX_RESPONSE_BYTES) {
                    $sizeExceeded = true;
                    return 0;
                }
                $responseBody .= $chunk;
                return $len;
            },
        ]);

        if ($body !== null && strtoupper($method) !== 'GET') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $ok = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($sizeExceeded) {
            throw new IntegrationNetworkException('Integration API response exceeded maximum allowed size');
        }
        if ($ok === false) {
            throw new IntegrationNetworkException("Integration API connection error: {$curlError}");
        }

        return [
            'status' => $httpCode,
            'body'   => $responseBody,
        ];
    }

    /**
     * Validates whether a target URL is safe and does not resolve to a private/internal network.
     *
     * @param string $url URL to validate.
     * @throws InvalidArgumentException If URL is forbidden.
     */
    public function assertUrlAllowed(string $url): void
    {
        $this->assertAndResolveUrl($url);
    }

    /**
     * Validates target URL via `SsrfGuard` and returns resolved connection parameters with safe IP.
     *
     * @param string $url URL to validate.
     * @return array{host: string, port: int, ip: string} Connection parameters.
     * @throws InvalidArgumentException If URL is forbidden.
     */
    public function assertAndResolveUrl(string $url): array
    {
        $parsed = SafeUriParser::parse($url);
        if ($parsed === null || $parsed->scheme === null || $parsed->host === null) {
            throw new InvalidArgumentException('Invalid URL format supplied for integration');
        }

        $scheme = $parsed->scheme;
        if ($scheme !== 'https' && $scheme !== 'http') {
            throw new InvalidArgumentException('Forbidden URL scheme: only HTTP and HTTPS are permitted');
        }

        $host = strtolower(trim($parsed->host, '[]'));
        $port = $parsed->port ?? ($scheme === 'https' ? 443 : 80);
        if ($this->isLocalDestinationHost($host)) {
            throw new InvalidArgumentException('Forbidden internal destination: localhost or private network');
        }

        try {
            $safeIp = SsrfGuard::resolveAndValidateHost($host, false, $this->dnsResolver);
        } catch (InvalidArgumentException $e) {
            if (str_contains($e->getMessage(), 'could not resolve')) {
                throw new InvalidArgumentException("Could not resolve host name: {$host}", 0, $e);
            }
            throw new InvalidArgumentException("Blocked private or internal IP address: {$host}", 0, $e);
        }

        return ['host' => $host, 'port' => $port, 'ip' => $safeIp];
    }

    /**
     * Checks whether an IP address belongs to any blocked private, reserved, or transition range.
     *
     * @param string $ip IP address.
     * @return bool True if IP is in a blocked range.
     */
    public function isIpBlocked(string $ip): bool
    {
        return !SsrfGuard::isPublicIp($ip);
    }

    private function isLocalDestinationHost(string $host): bool
    {
        return $host === 'localhost'
            || $host === 'localhost.localdomain'
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.localhost')
            || $host === '::1'
            || str_starts_with($host, 'fe80:');
    }
}
