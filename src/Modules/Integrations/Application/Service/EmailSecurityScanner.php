<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Integrations\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Modules\Integrations\Domain\Contract\IntegrationProviderInterface;
use App\Modules\Integrations\Domain\Contract\SecurityCheckResult;
use App\Modules\Integrations\Infrastructure\Provider\AbuseIpDbProvider;
use App\Modules\Integrations\Infrastructure\Provider\CertPlWarningListProvider;
use App\Modules\Integrations\Infrastructure\Provider\DnsRblProvider;
use App\Modules\Integrations\Infrastructure\Provider\DnsSpfDkimProvider;
use App\Modules\Integrations\Infrastructure\Provider\GoogleSafeBrowsingProvider;
use App\Modules\Integrations\Infrastructure\Provider\NullSecurityProvider;
use App\Modules\Integrations\Infrastructure\Provider\UrlHausProvider;
use App\Modules\Integrations\Infrastructure\Provider\VirusTotalProvider;
use App\Modules\Integrations\Infrastructure\Repository\SecurityIntegrationConfigLoader;
use App\Modules\Integrations\Infrastructure\Security\SsrfProtectionClient;
use Exception;
use PDO;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * High-performance Email Security Inspection Orchestrator.
 *
 * Orchestrates SPF/DKIM/DMARC (with trusted MTA `authserv-id` injection), DNS RBL/DBL,
 * CERT Polska Warning List v2 (exact + subdomain matching), AbuseIPDB, Google Safe Browsing,
 * URLhaus, and VirusTotal with multi-tier PSR-16 caching.
 */
final class EmailSecurityScanner
{
    private const string CACHE_PREFIX = 'sec_v1_';
    private const int MAX_URLS_PER_EMAIL = 20;

    /** @var array<string, SecurityCheckResult> L1 in-memory cache to prevent redundant lookups. */
    private array $memoryCache = [];

    private readonly SecurityIntegrationConfigLoader $configLoader;
    private readonly IntegrationProviderInterface $mockProvider;
    private readonly AbuseIpDbProvider $abuseIpDbProvider;
    private readonly GoogleSafeBrowsingProvider $safeBrowsingProvider;
    private readonly VirusTotalProvider $virusTotalProvider;
    private readonly UrlHausProvider $urlHausProvider;
    private readonly DnsSpfDkimProvider $dnsProvider;
    private readonly DnsRblProvider $rblProvider;
    private readonly CertPlWarningListProvider $certPlProvider;

    /**
     * @param list<string> $trustedAuthservIds Explicit receiving MTA hostnames trusted for `Authentication-Results`.
     */
    public function __construct(
        PDO|ConnectionInterface|null $db = null,
        private readonly ?CacheInterface $cache = null,
        ?SsrfProtectionClient $httpClient = null,
        ?EncryptionServiceInterface $encryption = null,
        array $trustedAuthservIds = [],
        ?DnsRblProvider $rblProvider = null,
        ?CertPlWarningListProvider $certPlProvider = null,
    ) {
        $client = $httpClient ?? new SsrfProtectionClient();
        $this->configLoader = new SecurityIntegrationConfigLoader($db, $encryption);
        $this->mockProvider = new NullSecurityProvider();
        $this->abuseIpDbProvider = new AbuseIpDbProvider($client, $this->mockProvider);
        $this->safeBrowsingProvider = new GoogleSafeBrowsingProvider($client, $this->mockProvider);
        $this->virusTotalProvider = new VirusTotalProvider($client, $this->mockProvider);
        $this->urlHausProvider = new UrlHausProvider($client, $this->mockProvider);
        $this->dnsProvider = new DnsSpfDkimProvider($trustedAuthservIds);
        $this->rblProvider = $rblProvider ?? new DnsRblProvider();
        $this->certPlProvider = $certPlProvider
            ?? new CertPlWarningListProvider($this->configLoader->extractPdo(), $client);
    }

    /**
     * Performs comprehensive security inspection of an incoming email.
     *
     * @param string                $fromAddress Sender address (e.g. 'John <john@example.com>').
     * @param string|null           $senderIp    Sender mail server IP address.
     * @param array<string>         $urls        Array of URLs found inside email body.
     * @param array<string, string> $headers     Message RFC 822 headers.
     * @return array<string, mixed> Consolidated verdict and granular breakdown.
     */
    public function scanEmail(
        string $fromAddress,
        ?string $senderIp,
        array $urls,
        array $headers = []
    ): array {
        $activeIntegrations = $this->loadActiveIntegrations();
        $trustedHosts = $this->configLoader->loadTrustedMailServerHosts();
        $effectiveDns = $this->dnsProvider->withTrustedAuthservIds($trustedHosts);

        $cachedHits = 0;
        $totalItems = 0;
        $results = [];

        $senderDomain = $this->extractDomain($fromAddress);
        if ($senderDomain !== '') {
            $domHash = hash('sha256', $senderDomain . '|' . ($headers['authentication-results'] ?? ''));
            $results['domain'] = $this->inspectCachedItem(
                self::CACHE_PREFIX . 'dom_' . $domHash,
                fn(): SecurityCheckResult => $this->inspectDomainAllSources(
                    $senderDomain,
                    $senderIp,
                    $headers,
                    $activeIntegrations,
                    $effectiveDns
                ),
                $totalItems,
                $cachedHits
            );
        }

        if ($senderIp !== null && $senderIp !== '' && filter_var($senderIp, FILTER_VALIDATE_IP) !== false) {
            $results['ip'] = $this->inspectCachedItem(
                self::CACHE_PREFIX . 'ip_' . hash('sha256', $senderIp),
                fn(): SecurityCheckResult => $this->checkIpWithActiveProvider($senderIp, $activeIntegrations),
                $totalItems,
                $cachedHits
            );
        }

        $urlResults = [];
        $uniqueUrls = array_slice(
            array_values(array_unique(array_filter(array_map('trim', $urls), static fn(string $u): bool => $u !== ''))),
            0,
            self::MAX_URLS_PER_EMAIL
        );
        foreach ($uniqueUrls as $url) {
            $urlResults[] = $this->inspectCachedItem(
                self::CACHE_PREFIX . 'url_' . hash('sha256', $url),
                fn(): SecurityCheckResult => $this->checkUrlWithActiveProviders($url, $activeIntegrations),
                $totalItems,
                $cachedHits
            );
        }
        $results['urls'] = $urlResults;

        return $this->buildConsolidatedVerdict($results, $totalItems, $cachedHits);
    }

    /**
     * @param array<string, array<string, mixed>> $integrations
     */
    private function inspectDomainAllSources(
        string $domain,
        ?string $senderIp,
        array $headers,
        array $integrations,
        DnsSpfDkimProvider $effectiveDns
    ): SecurityCheckResult {
        $certResult = $this->certPlProvider->checkDomain($domain);
        if (!$certResult->isSafe) {
            return $certResult;
        }

        if (isset($integrations['dns_rbl'])) {
            $dblResult = $this->rblProvider->checkDomain($domain, (array) ($integrations['dns_rbl']['config'] ?? []));
            if (!$dblResult->isSafe) {
                return $dblResult;
            }
        }

        return $effectiveDns->inspect($domain, $senderIp, $headers);
    }

    /**
     * @param callable(): SecurityCheckResult $compute
     */
    private function inspectCachedItem(
        string $cacheKey,
        callable $compute,
        int &$totalItems,
        int &$cachedHits
    ): SecurityCheckResult {
        $totalItems++;
        $cached = $this->getCache($cacheKey);
        if ($cached !== null) {
            $cachedHits++;
            return $cached;
        }

        $result = $compute();
        $this->setCache($cacheKey, $result, $result->cachedTtl);
        return $result;
    }

    /**
     * @param array<string, array<string, mixed>> $integrations
     */
    private function checkIpWithActiveProvider(string $ip, array $integrations): SecurityCheckResult
    {
        if (isset($integrations['dns_rbl'])) {
            $rbl = $this->rblProvider->checkIp($ip, (array) ($integrations['dns_rbl']['config'] ?? []));
            if (!$rbl->isSafe) {
                return $rbl;
            }
        }

        $result = null;
        if (isset($integrations['abuseipdb'])) {
            $integ = $integrations['abuseipdb'];
            $result = $this->abuseIpDbProvider->checkIp($ip, $integ['api_key'], $integ['config']);
        } elseif (isset($integrations['virustotal'])) {
            $integ = $integrations['virustotal'];
            $result = $this->virusTotalProvider->checkIp($ip, $integ['api_key'], $integ['config']);
        }

        return $result ?? $this->mockProvider->checkIp($ip, null, []);
    }

    /**
     * @param array<string, array<string, mixed>> $integrations
     */
    private function checkUrlWithActiveProviders(string $url, array $integrations): SecurityCheckResult
    {
        $certUrlCheck = $this->certPlProvider->checkDomain($url);
        if (!$certUrlCheck->isSafe) {
            return $certUrlCheck;
        }

        $providers = [
            'google_safe_browsing' => $this->safeBrowsingProvider,
            'urlhaus'              => $this->urlHausProvider,
            'virustotal'           => $this->virusTotalProvider,
        ];
        $lastSafeResult = null;
        foreach ($providers as $key => $provider) {
            if (!isset($integrations[$key])) {
                continue;
            }
            $integ = $integrations[$key];
            $res = $provider->checkUrl($url, $integ['api_key'], $integ['config']);
            if (!$res->isSafe) {
                return $res;
            }
            $lastSafeResult = $res;
        }

        return $lastSafeResult ?? $this->mockProvider->checkUrl($url, null, []);
    }

    /**
     * @param array<string, mixed> $results
     * @return array<string, mixed>
     */
    private function buildConsolidatedVerdict(array $results, int $totalItems, int $cachedHits): array
    {
        $threats = [];
        $domainResult = $results['domain'] ?? null;
        $ipResult = $results['ip'] ?? null;
        $urlResults = (array) ($results['urls'] ?? []);

        if ($domainResult instanceof SecurityCheckResult && !$domainResult->isSafe) {
            $threats[] = $domainResult->summary;
        }
        if ($ipResult instanceof SecurityCheckResult && !$ipResult->isSafe) {
            $threats[] = $ipResult->summary;
        }
        foreach ($urlResults as $uRes) {
            if ($uRes instanceof SecurityCheckResult && !$uRes->isSafe) {
                $threats[] = $uRes->summary;
            }
        }

        $hasThreat = $threats !== [];
        $totalUrls = count($urlResults);
        $urlMsg = $totalUrls > 0 ? "and links ({$totalUrls})" : 'no links';
        $headline = $hasThreat
            ? "Threat detected: {$threats[0]}"
            : "Message verified: Sender, SPF/DKIM {$urlMsg} – secure.";

        return [
            'is_safe'            => !$hasThreat,
            'status'             => $hasThreat ? 'danger' : 'safe',
            'badge_class'        => $hasThreat ? 'danger' : 'success',
            'icon'               => $hasThreat ? 'bi-shield-fill-exclamation' : 'bi-shield-fill-check',
            'headline'           => $headline,
            'threats'            => $threats,
            'total_items'        => $totalItems,
            'cached_items_count' => $cachedHits,
            'from_cache'         => $totalItems > 0 && $cachedHits === $totalItems,
            'domain_result'      => $domainResult?->toArray(),
            'ip_result'          => $ipResult?->toArray(),
            'url_results'        => array_map(static fn($r) => $r->toArray(), $urlResults),
        ];
    }

    private function extractDomain(string $address): string
    {
        if (preg_match('/<([^>]+)>/', $address, $m) === 1) {
            $address = $m[1];
        }
        if (str_contains($address, '@')) {
            $parts = explode('@', $address);
            return strtolower(trim((string) array_last($parts)));
        }

        return '';
    }

    private function getCache(string $key): ?SecurityCheckResult
    {
        return $this->memoryCache[$key] ?? $this->getFromPersistentCache($key);
    }

    private function getFromPersistentCache(string $key): ?SecurityCheckResult
    {
        if ($this->cache === null) {
            return null;
        }
        try {
            $data = $this->cache->psr()->get($key);
            if (is_array($data)) {
                return $this->memoryCache[$key] = SecurityCheckResult::fromArray($data);
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /** @return array<string, array{api_key: string|null, api_url: mixed, config: array<string, mixed>}> */
    private function loadActiveIntegrations(): array
    {
        return $this->configLoader->loadActiveIntegrations();
    }

    private function setCache(string $key, SecurityCheckResult $result, int $ttl): void
    {
        $this->memoryCache[$key] = $result;
        if ($this->cache === null) {
            return;
        }
        try {
            $this->cache->psr()->set($key, $result->toArray(), $ttl);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }
}
