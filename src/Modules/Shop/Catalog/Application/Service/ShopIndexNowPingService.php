<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontDashboardAnalyticsRepository;
use Closure;
use PDO;

/**
 * Batched `IndexNow` Search Engine Ping Service:
 * - Resolves `shop.indexnow_api_url` and `shop.indexnow_api_key` via `SqlStorefrontDashboardAnalyticsRepository`
 *   (Zero Hardcoded External Domains Imperative)
 * - Returns safe `false` without any outbound network call when unconfigured or blocked by `SsrfGuard`
 */
final readonly class ShopIndexNowPingService
{
    private SqlStorefrontDashboardAnalyticsRepository $settingsRepo;

    /**
     * @param ?Closure(string, array<string, mixed>): int $httpTransport
     * @param ?Closure(string): list<string>              $dnsResolver
     */
    public function __construct(
        PDO $pdo,
        private ?Closure $httpTransport = null,
        private ?Closure $dnsResolver = null,
        ?SqlStorefrontDashboardAnalyticsRepository $settingsRepo = null
    ) {
        $this->settingsRepo = $settingsRepo ?? new SqlStorefrontDashboardAnalyticsRepository($pdo);
    }

    /**
     * @param list<string> $urls
     */
    public function pingUrls(string $host, array $urls): bool
    {
        $cleanUrls = array_values(array_filter(array_map('trim', $urls), static fn(string $u): bool => $u !== ''));
        [$endpoint, $apiKey] = $this->settingsRepo->fetchIndexNowSettings();
        if (
            $cleanUrls === []
            || trim($host) === ''
            || $endpoint === ''
            || $apiKey === ''
            || !SsrfGuard::isUrlSafe($endpoint, false, $this->dnsResolver)
        ) {
            return false;
        }

        $payload = [
            'host'    => strtolower(trim($host)),
            'key'     => $apiKey,
            'urlList' => array_slice($cleanUrls, 0, 500),
        ];

        $status = $this->httpTransport !== null
            ? ($this->httpTransport)($endpoint, $payload)
            : $this->sendHttpJson($endpoint, $payload);

        return $status >= 200 && $status < 300;
    }

    /** @param array<string, mixed> $payload */
    private function sendHttpJson(string $endpoint, array $payload): int
    {
        $ch = curl_init($endpoint);
        if ($ch === false) {
            return 0;
        }
        $curlOpts = SsrfGuard::buildPinnedCurlOptions($endpoint, false, $this->dnsResolver);
        $curlOpts[CURLOPT_POST] = true;
        $curlOpts[CURLOPT_POSTFIELDS] = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        $curlOpts[CURLOPT_HTTPHEADER] = [
            'Content-Type: application/json',
            'User-Agent: AmmonlyStore/2.0',
        ];
        $curlOpts[CURLOPT_TIMEOUT] = 4;
        $curlOpts[CURLOPT_CONNECTTIMEOUT] = 2;
        curl_setopt_array($ch, $curlOpts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return $raw === false ? 0 : $status;
    }
}
