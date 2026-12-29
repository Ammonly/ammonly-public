<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\SecurityCheckResult;
use Exception;

/**
 * Google Safe Browsing v4 Security Provider for malicious link and phishing detection.
 */
final class GoogleSafeBrowsingProvider extends AbstractUrlReputationProvider
{
    private const string PROVIDER_NAME = 'Google Safe Browsing';

    public function getDriver(): string
    {
        return 'google_safe_browsing';
    }

    protected function queryRemoteUrl(string $url, ?string $apiKey, array $config): SecurityCheckResult
    {
        $timeout = (int) ($config['timeout_seconds'] ?? 3);
        $baseUrl = rtrim(trim((string) ($config['api_url'] ?? '')), '/');
        $separator = str_contains($baseUrl, '?') ? '&' : '?';
        $endpoint = $baseUrl . $separator . 'key=' . urlencode((string) $apiKey);

        $payload = json_encode([
            'client' => [
                'clientId'      => 'ammonly',
                'clientVersion' => '1.0.0',
            ],
            'threatInfo' => [
                'threatTypes'      => (array) ($config['threat_types'] ?? [
                    'MALWARE',
                    'SOCIAL_ENGINEERING',
                    'UNWANTED_SOFTWARE',
                    'POTENTIALLY_HARMFUL_APPLICATION',
                ]),
                'platformTypes'    => ['ANY_PLATFORM'],
                'threatEntryTypes' => ['URL'],
                'threatEntries'    => [['url' => $url]],
            ],
        ], JSON_THROW_ON_ERROR);

        try {
            $response = $this->httpClient->request(
                url: $endpoint,
                method: 'POST',
                headers: [
                    'Content-Type' => 'application/json',
                    'Accept'       => 'application/json',
                ],
                body: $payload,
                timeout: $timeout
            );

            return $this->parseResponse($response, $url);
        } catch (Exception $e) {
            $sanitized = preg_replace(
                '/([?&](?:key|apikey|api_key|token)=)[^&\s]+/i',
                '$1[REDACTED]',
                $e->getMessage()
            );
            error_log('[GoogleSafeBrowsingProvider] Request failed: ' . ($sanitized ?? 'connection_error'));

            return new SecurityCheckResult(
                type: 'url',
                target: $url,
                isSafe: true,
                status: 'unknown',
                summary: 'Google Safe Browsing: Connection error (service unreachable)',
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
                summary: "Google Safe Browsing: Service unavailable (HTTP status: {$response['status']})",
                provider: self::PROVIDER_NAME,
                details: ['http_status' => $response['status']],
                cachedTtl: 300
            );
        }

        /** @var array{matches?: array<array<string, mixed>>} $json */
        $json = json_decode($response['body'], true);
        $matches = $json['matches'] ?? [];

        if (!empty($matches)) {
            $firstThreat = (string) ($matches[0]['threatType'] ?? 'MALWARE');
            return new SecurityCheckResult(
                type: 'url',
                target: $url,
                isSafe: false,
                status: 'dangerous',
                summary: "Google Safe Browsing: Threat detected in link ({$firstThreat})",
                provider: self::PROVIDER_NAME,
                details: ['matches' => $matches],
                cachedTtl: 86400
            );
        }

        return new SecurityCheckResult(
            type: 'url',
            target: $url,
            isSafe: true,
            status: 'safe',
            summary: 'Google Safe Browsing: Link is verified and clean',
            provider: self::PROVIDER_NAME,
            details: ['matches' => []],
            cachedTtl: 86400
        );
    }
}
