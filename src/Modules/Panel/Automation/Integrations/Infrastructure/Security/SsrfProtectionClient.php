<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Core\Security\Http\SsrfPinnedHttpClient;
use App\Modules\Panel\Automation\Integrations\Domain\Exception\IntegrationNetworkException;
use App\Shared\Http\SafeUriParser;
use Closure;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * OWASP ASVS v4.0.3 & NIST SP 800-53 compliant HTTP client adapter for Integrations.
 *
 * Delegates all outbound cURL execution, DNS-rebinding IP pinning (`CURLOPT_RESOLVE`),
 * TLS verification, CRLF header validation, and bounded response buffering to the central
 * `SsrfPinnedHttpClient`, mapping transport failures to `IntegrationNetworkException`.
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
     * Executes an outbound HTTP request via `SsrfPinnedHttpClient` with strict timeout limits.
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

        $upperMethod = strtoupper($method);
        $effectiveBody = ($body !== null && $upperMethod !== 'GET') ? $body : null;
        $client = new SsrfPinnedHttpClient(
            allowPrivate: false,
            timeoutSeconds: max(1, min($timeout, 10)),
            maxResponseBytes: self::MAX_RESPONSE_BYTES,
            dnsResolver: $this->dnsResolver,
        );

        try {
            $response = $client->request($upperMethod, $url, $headers, $effectiveBody);
        } catch (UnexpectedValueException $e) {
            if (str_contains($e->getMessage(), 'exceeded max size limit')) {
                throw new IntegrationNetworkException(
                    'Integration API response exceeded maximum allowed size',
                    0,
                    $e
                );
            }
            throw new IntegrationNetworkException("Integration API connection error: {$e->getMessage()}", 0, $e);
        }

        return [
            'status' => $response['status'],
            'body'   => $response['body'],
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
