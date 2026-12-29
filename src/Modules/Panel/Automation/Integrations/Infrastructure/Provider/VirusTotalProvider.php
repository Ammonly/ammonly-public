<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\IntegrationProviderInterface;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\SecurityCheckResult;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use Exception;

/**
 * VirusTotal API v3 Security Provider for comprehensive multi-engine threat analysis.
 */
final class VirusTotalProvider implements IntegrationProviderInterface
{
    public function __construct(
        private readonly SsrfProtectionClientInterface $httpClient,
        private readonly IntegrationProviderInterface $mockProvider = new NullSecurityProvider()
    ) {
    }

    public function getDriver(): string
    {
        return 'virustotal';
    }

    public function checkIp(string $ip, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        if ($this->isMockOrUnconfigured($apiKey, $config)) {
            return $this->mockProvider->checkIp($ip, $apiKey, $config);
        }

        $timeout = (int) ($config['timeout_seconds'] ?? 3);
        $baseUrl = rtrim(trim((string) ($config['api_url'] ?? '')), '/');
        $endpoint = $baseUrl . '/ip_addresses/' . urlencode($ip);

        return $this->queryVirusTotalEndpoint($endpoint, 'ip', $ip, (string) $apiKey, $timeout, $config);
    }

    public function checkDomain(string $domain, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        if ($this->isMockOrUnconfigured($apiKey, $config)) {
            return $this->mockProvider->checkDomain($domain, $apiKey, $config);
        }

        $timeout = (int) ($config['timeout_seconds'] ?? 3);
        $baseUrl = rtrim(trim((string) ($config['api_url'] ?? '')), '/');
        $endpoint = $baseUrl . '/domains/' . urlencode($domain);

        return $this->queryVirusTotalEndpoint($endpoint, 'domain', $domain, (string) $apiKey, $timeout, $config);
    }

    public function checkUrl(string $url, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        if ($this->isMockOrUnconfigured($apiKey, $config)) {
            return $this->mockProvider->checkUrl($url, $apiKey, $config);
        }

        $urlId = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
        $timeout = (int) ($config['timeout_seconds'] ?? 3);
        $baseUrl = rtrim(trim((string) ($config['api_url'] ?? '')), '/');
        $endpoint = $baseUrl . '/urls/' . $urlId;

        return $this->queryVirusTotalEndpoint($endpoint, 'url', $url, (string) $apiKey, $timeout, $config);
    }

    private function isMockOrUnconfigured(?string $apiKey, array $config): bool
    {
        $apiUrl = trim((string) ($config['api_url'] ?? ''));
        return !empty($config['mock_mode'])
            || empty($apiKey)
            || str_starts_with((string) $apiKey, 'demo_')
            || $apiUrl === '';
    }

    /**
     * Helper to query VirusTotal v3 and parse analysis statistics.
     *
     * @param string               $endpoint Target VirusTotal endpoint.
     * @param string               $type     Check type ('ip', 'domain', 'url').
     * @param string               $target   Original target value.
     * @param string               $apiKey   VirusTotal x-apikey.
     * @param int                  $timeout  Timeout in seconds.
     * @param array<string, mixed> $config   Custom options.
     * @return SecurityCheckResult
     */
    private function queryVirusTotalEndpoint(
        string $endpoint,
        string $type,
        string $target,
        string $apiKey,
        int $timeout,
        array $config
    ): SecurityCheckResult {
        try {
            $response = $this->httpClient->request(
                url: $endpoint,
                method: 'GET',
                headers: [
                    'x-apikey' => $apiKey,
                    'Accept'   => 'application/json',
                ],
                timeout: $timeout
            );

            if ($response['status'] !== 200) {
                return new SecurityCheckResult(
                    type: $type,
                    target: $target,
                    isSafe: true,
                    status: 'unknown',
                    summary: "VirusTotal: Service unavailable (HTTP status: {$response['status']})",
                    provider: 'VirusTotal',
                    details: ['http_status' => $response['status']],
                    cachedTtl: 300
                );
            }

            /** @var array{data?: array{attributes?: array<string, mixed>}} $json */
            $json = json_decode($response['body'], true);
            $attributes = $json['data']['attributes'] ?? [];
            $stats = (array) ($attributes['last_analysis_stats'] ?? []);

            $malicious = (int) ($stats['malicious'] ?? 0);
            $suspicious = (int) ($stats['suspicious'] ?? 0);
            $harmless = (int) ($stats['harmless'] ?? 0);
            $threshold = (int) ($config['max_malicious_engines_threshold'] ?? 1);

            $isSafe = $malicious < $threshold && $suspicious === 0;
            $status = match (true) {
                $isSafe => 'safe',
                $malicious >= 3 => 'dangerous',
                default => 'suspicious',
            };
            $summary = $isSafe
                ? "VirusTotal: Verified (Malicious engines: {$malicious}, Harmless: {$harmless})"
                : "VirusTotal: Threat detected by {$malicious} antivirus engines";

            return new SecurityCheckResult(
                type: $type,
                target: $target,
                isSafe: $isSafe,
                status: $status,
                summary: $summary,
                provider: 'VirusTotal',
                details: [
                    'malicious'  => $malicious,
                    'suspicious' => $suspicious,
                    'harmless'   => $harmless,
                    'threshold'  => $threshold,
                ],
                cachedTtl: 86400
            );
        } catch (Exception $e) {
            $sanitized = preg_replace(
                '/([?&](?:key|apikey|api_key|token)=)[^&\s]+/i',
                '$1[REDACTED]',
                $e->getMessage()
            );
            error_log('[VirusTotalProvider] Request failed: ' . ($sanitized ?? 'connection_error'));

            return new SecurityCheckResult(
                type: $type,
                target: $target,
                isSafe: true,
                status: 'unknown',
                summary: 'VirusTotal: Connection error (service unreachable)',
                provider: 'VirusTotal',
                details: ['error' => 'connection_failed'],
                cachedTtl: 300
            );
        }
    }
}
