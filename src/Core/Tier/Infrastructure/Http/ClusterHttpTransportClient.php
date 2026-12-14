<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Infrastructure\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use Closure;
use InvalidArgumentException;
use OpenSSLCertificate;
use UnexpectedValueException;

/**
 * Outbound HTTPS/HTTP client for cluster pairing handshakes and health probes with DNS-pinned SSRF guard,
 * strict loopback rejection, X.509 validity window enforcement, and constant-time SPKI public-key pinning.
 *
 * @package App\Core\Tier\Infrastructure\Http
 */
final readonly class ClusterHttpTransportClient
{
    private const string SHA256_PREFIX = 'SHA256:';
    private ?Closure $runner;
    private ?Closure $peerCertFetcher;
    private ?Closure $dnsResolver;

    /**
     * @param callable|null                        $transportRunner        Custom transport runner callable for tests.
     * @param (callable(string): string)|null      $peerCertificateFetcher Optional TLS peer PEM fetcher override.
     * @param (callable(string): list<string>)|null $dnsResolver           Optional DNS resolver override for tests.
     */
    public function __construct(
        private string $basePath,
        private bool $allowPrivateNetworkNodes = true,
        ?callable $transportRunner = null,
        ?callable $peerCertificateFetcher = null,
        ?callable $dnsResolver = null,
        private bool $allowLoopbackForTests = false,
        private ?int $nowOverride = null,
        private int $connectTimeoutMs = 5000,
    ) {
        $this->runner = $transportRunner !== null ? Closure::fromCallable($transportRunner) : null;
        $this->peerCertFetcher = $peerCertificateFetcher !== null
            ? Closure::fromCallable($peerCertificateFetcher)
            : null;
        $this->dnsResolver = $dnsResolver !== null ? Closure::fromCallable($dnsResolver) : null;
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: string}
     */
    public function send(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?string $tlsCertFingerprint = null,
    ): array {
        $pinnedCurlOptions = SsrfGuard::buildPinnedCurlOptions(
            $url,
            $this->allowPrivateNetworkNodes,
            $this->dnsResolver
        );
        $pinnedIp = $this->extractPinnedIp($url, $pinnedCurlOptions);
        if (!$this->allowLoopbackForTests) {
            $this->assertTargetNotLoopback($url, $pinnedIp);
        }

        $pinnedSpki = null;
        $hasPin = $tlsCertFingerprint !== null && trim($tlsCertFingerprint) !== '';
        if ($hasPin && ($this->runner === null || $this->peerCertFetcher !== null)) {
            $pinnedSpki = $this->verifyPeerCertificatePin($url, (string) $tlsCertFingerprint, $pinnedIp);
        }

        if ($this->runner !== null) {
            /** @var array{status: int, body: string} */
            return ($this->runner)($url, $headers, $method, $body, $tlsCertFingerprint);
        }

        return $this->executeCurl($method, $url, $headers, $body, $pinnedSpki, $pinnedCurlOptions);
    }

    /**
     * Verifies the remote server's leaf X.509 certificate validity window (`validFrom_time_t <= now <= validTo_time_t`)
     * and SHA-256 fingerprint in constant time, returning its libcurl `sha256//<base64-spki>` public-key pin.
     */
    public function verifyPeerCertificatePin(
        string $url,
        string $expectedFingerprint,
        ?string $pinnedIp = null,
    ): string {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'https' && $this->peerCertFetcher === null) {
            throw new UnexpectedValueException('TLS certificate pinning requires an https:// endpoint URL.');
        }

        $certPem = $this->peerCertFetcher !== null
            ? (string) ($this->peerCertFetcher)($url)
            : $this->fetchLivePeerCertificatePem($url, $pinnedIp);

        $this->assertCertificateValidityWindow($certPem);

        $rawHex = openssl_x509_fingerprint($certPem, 'sha256');
        if (!is_string($rawHex) || $rawHex === '') {
            throw new UnexpectedValueException('Unable to compute SHA-256 digest of remote TLS peer certificate.');
        }

        $actualFp = self::SHA256_PREFIX . implode(':', str_split(strtoupper($rawHex), 2));
        $normalizedExpected = $this->normalizeFingerprint($expectedFingerprint);
        if (!hash_equals($normalizedExpected, $actualFp)) {
            throw new UnexpectedValueException(
                sprintf(
                    'Remote TLS certificate fingerprint mismatch: expected %s, got %s.',
                    $normalizedExpected,
                    $actualFp
                )
            );
        }

        return $this->extractSpkiPin($certPem);
    }

    /**
     * @param list<string> $headers
     * @param array<int, mixed> $pinnedCurlOptions
     * @return array{status: int, body: string}
     */
    private function executeCurl(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        ?string $pinnedSpki,
        array $pinnedCurlOptions,
    ): array {
        $ch = curl_init();
        curl_setopt_array($ch, $pinnedCurlOptions);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, max(10, $this->connectTimeoutMs));

        if ($pinnedSpki !== null && defined('CURLOPT_PINNEDPUBLICKEY')) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            curl_setopt($ch, CURLOPT_PINNEDPUBLICKEY, $pinnedSpki);
        } else {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            $clusterCa = rtrim($this->basePath, '/\\') . '/storage/cluster/cluster_ca.crt';
            if (is_file($clusterCa)) {
                curl_setopt($ch, CURLOPT_CAINFO, $clusterCa);
            }
        }

        if ($body !== null && $body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        /** @var string|false $raw */
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch);

        if ($raw === false) {
            throw new UnexpectedValueException('Cluster HTTP transport failed: ' . $err);
        }

        return ['status' => $code, 'body' => $raw];
    }

    private function assertCertificateValidityWindow(string $certPem): void
    {
        $parsed = openssl_x509_parse($certPem);
        if (!is_array($parsed) || !isset($parsed['validFrom_time_t'], $parsed['validTo_time_t'])) {
            throw new UnexpectedValueException('Unable to parse X.509 validity window of remote TLS peer certificate.');
        }

        $now = $this->nowOverride ?? time();
        $validFrom = (int) $parsed['validFrom_time_t'];
        $validTo = (int) $parsed['validTo_time_t'];
        if ($now < $validFrom || $now > $validTo) {
            throw new UnexpectedValueException('Remote TLS peer certificate is expired or not yet valid.');
        }
    }

    private function assertTargetNotLoopback(string $url, ?string $pinnedIp): void
    {
        $rawHost = (string) parse_url($url, PHP_URL_HOST);
        if ($this->isLoopbackHostOrIp($rawHost)) {
            throw new InvalidArgumentException('Loopback endpoints are forbidden for cluster HTTP transport.');
        }
        if ($pinnedIp !== null && $this->isLoopbackHostOrIp($pinnedIp)) {
            throw new InvalidArgumentException('DNS-resolved loopback endpoints are forbidden for cluster transport.');
        }
    }

    private function isLoopbackHostOrIp(string $candidate): bool
    {
        $clean = strtolower(trim($candidate, " \t\n\r\0\x0B[]"));
        $isLoopbackHost = $clean === 'localhost'
            || str_ends_with($clean, '.localhost')
            || $clean === '0.0.0.0'
            || $clean === '::';
        if ($clean === '' || $isLoopbackHost) {
            return $clean !== '';
        }
        if (filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return str_starts_with($clean, '127.');
        }

        return filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            && $this->isLoopbackIpv6($clean);
    }

    private function isLoopbackIpv6(string $clean): bool
    {
        $packed = inet_pton($clean);
        if ($packed === false || strlen($packed) !== 16) {
            return true;
        }
        if ($packed === str_repeat("\x00", 15) . "\x01" || $packed === str_repeat("\x00", 16)) {
            return true;
        }

        return substr($packed, 0, 12) === str_repeat("\x00", 10) . "\xff\xff" && ord($packed[12]) === 127;
    }

    /**
     * @param array<int, mixed> $pinnedCurlOptions
     */
    private function extractPinnedIp(string $url, array $pinnedCurlOptions): ?string
    {
        $entries = $pinnedCurlOptions[CURLOPT_RESOLVE] ?? null;
        if (!is_array($entries) || !isset($entries[0]) || !is_string($entries[0])) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: $defaultPort);
        $prefix = $host . ':' . $port . ':';

        if (!str_starts_with(strtolower($entries[0]), $prefix)) {
            return null;
        }

        return trim(substr($entries[0], strlen($prefix)), '[]');
    }

    private function fetchLivePeerCertificatePem(string $url, ?string $pinnedIp = null): string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);
        $connectIp = ($pinnedIp !== null && $pinnedIp !== '') ? $pinnedIp : $host;
        $target = filter_var($connectIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? "ssl://[{$connectIp}]:{$port}"
            : "ssl://{$connectIp}:{$port}";

        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'SNI_enabled' => true,
                'peer_name' => $host,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client($target, $errno, $errstr, 5.0, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($stream)) {
            throw new UnexpectedValueException(
                sprintf('TLS peer connection failed (%s:%d): %s', $host, $port, $errstr)
            );
        }

        $params = stream_context_get_params($stream);
        fclose($stream);
        $cert = $params['options']['ssl']['peer_certificate'] ?? null;
        if (!$cert instanceof OpenSSLCertificate) {
            throw new UnexpectedValueException('Remote TLS server did not present an X.509 peer certificate.');
        }

        $pem = '';
        openssl_x509_export($cert, $pem);

        return $pem;
    }

    private function extractSpkiPin(string $certPem): string
    {
        $pubKey = openssl_pkey_get_public($certPem);
        $details = $pubKey !== false ? openssl_pkey_get_details($pubKey) : false;
        $pubPem = is_array($details) && isset($details['key']) && is_string($details['key']) ? $details['key'] : '';
        $b64 = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $pubPem) ?? '';
        $der = base64_decode($b64, true);
        if (!is_string($der) || $der === '') {
            throw new UnexpectedValueException('Failed to extract SPKI public key from peer X.509 certificate.');
        }

        return 'sha256//' . base64_encode(hash('sha256', $der, true));
    }

    private function normalizeFingerprint(string $fp): string
    {
        $clean = strtoupper(trim($fp));
        if (str_starts_with($clean, self::SHA256_PREFIX)) {
            $hexOnly = str_replace(':', '', substr($clean, strlen(self::SHA256_PREFIX)));
            return strlen($hexOnly) === 64
                ? self::SHA256_PREFIX . implode(':', str_split($hexOnly, 2))
                : $clean;
        }

        $hexOnly = str_replace(':', '', $clean);
        return self::SHA256_PREFIX . implode(':', str_split($hexOnly, 2));
    }
}
