<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Contract\RichMediaIntegrationProviderInterface;
use App\Core\Cms\Infrastructure\Repository\SqlRichMediaIntegrationRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierSearchIndexingPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use PDO;

/**
 * Tier-agnostic batched `IndexNow` Search Engine Ping Service driven strictly by `#80 Integrations`
 * (`{prefix}mod_integrations_records` where `driver = 'indexnow'` and `status = 'active'`)
 * and gated by `TierSearchIndexingPolicy` (`{prefix}core_tiers.is_search_indexable = 1`).
 */
final readonly class IndexNowPingService
{
    private AppTier $tier;
    private RichMediaIntegrationProviderInterface $integrationProvider;

    /**
     * @param ?Closure(string, array<string, mixed>): int $httpTransport
     * @param ?Closure(string): list<string>              $dnsResolver
     */
    public function __construct(
        private PDO $pdo,
        private ?Closure $httpTransport = null,
        private ?Closure $dnsResolver = null,
        ?RichMediaIntegrationProviderInterface $integrationProvider = null,
        private ?TierSearchIndexingPolicy $indexingPolicy = null,
        ?AppTier $tier = null,
    ) {
        $this->tier = $tier ?? (new TierPrefixResolver(pdo: $pdo))->resolveTier();
        $this->integrationProvider = $integrationProvider
            ?? new SqlRichMediaIntegrationRepository($pdo, $this->tier->prefix());
    }

    /**
     * @param list<string> $urls
     */
    public function pingUrls(string $host, array $urls): bool
    {
        if (!$this->isTargetTierIndexable()) {
            return false;
        }
        $cleanUrls = array_values(array_filter(array_map('trim', $urls), static fn(string $u): bool => $u !== ''));
        $integration = $this->integrationProvider->findActiveIntegration('indexnow');
        $endpoint = is_array($integration) ? $integration['api_url'] : '';
        $apiKey = is_array($integration) ? $integration['api_key'] : '';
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
            'User-Agent: Ammonly/2.0',
        ];
        $curlOpts[CURLOPT_TIMEOUT] = 4;
        $curlOpts[CURLOPT_CONNECTTIMEOUT] = 2;
        curl_setopt_array($ch, $curlOpts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return $raw === false ? 0 : $status;
    }

    private function isTargetTierIndexable(): bool
    {
        if ($this->indexingPolicy !== null) {
            return $this->indexingPolicy->isTierIndexable($this->tier);
        }
        $tiersTable = $this->tier->prefix() . 'core_tiers';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $tiersTable) === []) {
            return !$this->tier->isControlPlane();
        }

        return (new TierSearchIndexingPolicy($this->pdo))->isTierIndexable($this->tier);
    }
}
