<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\SecurityCheckResult;
use Exception;

/**
 * abuse.ch URLhaus Security Provider for community-driven malware URL checking.
 */
final class UrlHausProvider extends AbstractUrlReputationProvider
{
    private const string PROVIDER_NAME = 'URLhaus (abuse.ch)';

    public function getDriver(): string
    {
        return 'urlhaus';
    }

    protected function queryRemoteUrl(string $url, ?string $apiKey, array $config): SecurityCheckResult
    {
        $timeout = (int) ($config['timeout_seconds'] ?? 3);
        $baseUrl = rtrim(trim((string) ($config['api_url'] ?? '')), '/');
        $endpoint = str_ends_with($baseUrl, '/url') ? $baseUrl . '/' : $baseUrl . '/url/';

        try {
            $headers = ['Accept' => 'application/json'];
            if (!empty($apiKey) && !str_starts_with($apiKey, 'demo_')) {
                $headers['Auth-Key'] = $apiKey;
            }

            $response = $this->httpClient->request(
                url: $endpoint,
                method: 'POST',
                headers: $headers,
                body: http_build_query(['url' => $url]),
                timeout: $timeout
            );

            return $this->parseResponse($response, $url);
        } catch (Exception $e) {
            $sanitized = preg_replace(
                '/([?&](?:key|apikey|api_key|token)=)[^&\s]+/i',
                '$1[REDACTED]',
                $e->getMessage()
            );
            error_log('[UrlHausProvider] Request failed: ' . ($sanitized ?? 'connection_error'));

            return new SecurityCheckResult(
                type: 'url',
                target: $url,
                isSafe: true,
                status: 'unknown',
                summary: 'URLhaus: Connection error (service unreachable)',
                provider: self::PROVIDER_NAME,
                details: ['error' => 'connection_failed'],
                cachedTtl: 300
            );
        }
    }

    /**
     * @param array{status: int, body: string, headers?: array<string, string>} $response
     */
    private function parseResponse(array $response, string $url): SecurityCheckResult
    {
        if ($response['status'] !== 200) {
            return new SecurityCheckResult(
                type: 'url',
                target: $url,
                isSafe: true,
                status: 'unknown',
                summary: "URLhaus: Service unavailable (HTTP status: {$response['status']})",
                provider: self::PROVIDER_NAME,
                details: ['http_status' => $response['status']],
                cachedTtl: 300
            );
        }

        /** @var array{query_status?: string, url_status?: string, threat?: string} $json */
        $json = json_decode($response['body'], true);
        $queryStatus = (string) ($json['query_status'] ?? 'no_results');

        if ($queryStatus === 'ok') {
            $threat = (string) ($json['threat'] ?? 'malware_download');
            return new SecurityCheckResult(
                type: 'url',
                target: $url,
                isSafe: false,
                status: 'dangerous',
                summary: "URLhaus: Malware distribution detected ({$threat})",
                provider: self::PROVIDER_NAME,
                details: $json,
                cachedTtl: 86400
            );
        }

        return new SecurityCheckResult(
            type: 'url',
            target: $url,
            isSafe: true,
            status: 'safe',
            summary: 'URLhaus: No threats found in abuse.ch malware database',
            provider: self::PROVIDER_NAME,
            details: ['query_status' => $queryStatus],
            cachedTtl: 86400
        );
    }
}
