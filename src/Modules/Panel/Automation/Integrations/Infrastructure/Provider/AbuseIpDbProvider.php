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
 * AbuseIPDB v2 Security Provider for IP reputation, abuse reports, and botnet tracking.
 */
final class AbuseIpDbProvider implements IntegrationProviderInterface
{
    private const string PROVIDER_NAME = 'AbuseIPDB';

    public function __construct(
        private readonly SsrfProtectionClientInterface $httpClient,
        private readonly IntegrationProviderInterface $mockProvider = new NullSecurityProvider()
    ) {
    }

    public function getDriver(): string
    {
        return 'abuseipdb';
    }

    public function checkIp(string $ip, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        if ($this->isMockMode($apiKey, $config)) {
            return $this->mockProvider->checkIp($ip, $apiKey, $config);
        }

        return $this->queryRemoteIp($ip, $apiKey, $config);
    }

    private function isMockMode(?string $apiKey, array $config): bool
    {
        $apiUrl = trim((string) ($config['api_url'] ?? ''));
        return !empty($config['mock_mode'])
            || empty($apiKey)
            || str_starts_with((string) $apiKey, 'demo_')
            || $apiUrl === '';
    }

    private function queryRemoteIp(string $ip, ?string $apiKey, array $config): SecurityCheckResult
    {
        $threshold = (int) ($config['max_abuse_confidence_threshold'] ?? 25);
        $timeout = (int) ($config['timeout_seconds'] ?? 3);
        $baseUrl = rtrim(trim((string) ($config['api_url'] ?? '')), '/');
        $separator = str_contains($baseUrl, '?') ? '&' : '?';
        $endpoint = $baseUrl . $separator . 'ipAddress=' . urlencode($ip) . '&maxAgeInDays=90';

        try {
            $response = $this->httpClient->request(
                url: $endpoint,
                method: 'GET',
                headers: [
                    'Key'    => (string) $apiKey,
                    'Accept' => 'application/json',
                ],
                timeout: $timeout
            );

            if ($response['status'] !== 200) {
                return new SecurityCheckResult(
                    type: 'ip',
                    target: $ip,
                    isSafe: true,
                    status: 'unknown',
                    summary: "AbuseIPDB: Service unavailable (HTTP status: {$response['status']})",
                    provider: self::PROVIDER_NAME,
                    details: ['http_status' => $response['status']],
                    cachedTtl: 300
                );
            }

            /** @var array{data?: array<string, mixed>} $json */
            $json = json_decode($response['body'], true);
            $data = $json['data'] ?? [];
            $score = (int) ($data['abuseConfidenceScore'] ?? 0);
            $totalReports = (int) ($data['totalReports'] ?? 0);
            $country = (string) ($data['countryCode'] ?? 'Unknown');
            $isSafe = $score < $threshold;

            $status = 'suspicious';
            if ($isSafe) {
                $status = 'safe';
            } elseif ($score >= 75) {
                $status = 'dangerous';
            }

            $summary = $isSafe
                ? "AbuseIPDB: Sender server is verified and clean (Abuse score: {$score}%, Reports: {$totalReports})"
                : "AbuseIPDB: Suspicious server detected (Abuse score: {$score}%, Reports: {$totalReports})";

            return new SecurityCheckResult(
                type: 'ip',
                target: $ip,
                isSafe: $isSafe,
                status: $status,
                summary: $summary,
                provider: self::PROVIDER_NAME,
                details: [
                    'abuse_confidence_score' => $score,
                    'total_reports'          => $totalReports,
                    'country_code'           => $country,
                    'threshold'              => $threshold,
                ],
                cachedTtl: 86400
            );
        } catch (Exception $e) {
            $sanitized = preg_replace(
                '/([?&](?:key|apikey|api_key|token)=)[^&\s]+/i',
                '$1[REDACTED]',
                $e->getMessage()
            );
            error_log('[AbuseIpDbProvider] Request failed: ' . ($sanitized ?? 'connection_error'));

            return new SecurityCheckResult(
                type: 'ip',
                target: $ip,
                isSafe: true,
                status: 'unknown',
                summary: 'AbuseIPDB: Connection error (service unreachable)',
                provider: self::PROVIDER_NAME,
                details: ['error' => 'connection_failed'],
                cachedTtl: 300
            );
        }
    }

    public function checkDomain(string $domain, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        return $this->mockProvider->checkDomain($domain, $apiKey, $config);
    }

    public function checkUrl(string $url, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        return $this->mockProvider->checkUrl($url, $apiKey, $config);
    }
}
