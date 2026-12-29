<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Contract\RichMediaIntegrationProviderInterface;
use App\Core\Cms\Infrastructure\Repository\SqlRichMediaIntegrationRepository;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Modules\Cms\Start\Settings\Domain\Model\ReleaseFeedSnapshot;
use App\Shared\Http\SafeUriParser;
use Closure;
use InvalidArgumentException;

/**
 * Fetches, parses, and caches external software release metadata for `ReleaseFeedWidgetBlock`
 * with `SsrfGuard` IP-pinning, `#80 Integrations` support, anti-stampede locking, and stale-while-error fallback.
 *
 * @package App\Modules\Cms\Start\Settings\Application\Service
 */
final readonly class ReleaseFeedFetcherService
{
    public const int DEFAULT_CACHE_TTL = 1800;
    public const int MIN_CACHE_TTL = 300;
    public const int MAX_CACHE_TTL = 86400;
    public const int FAILURE_BACKOFF_SECONDS = 120;
    public const int MAX_RESPONSE_BYTES = 262144;
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_DRIVERS = [
        'release_feed',
        'github_releases',
        'github_releases_json',
        'gitlab_releases',
        'atom_feed',
    ];

    private string $cacheBaseDir;

    /**
     * @param ?Closure(string, array<int, string>): ?string $httpTransport Optional deterministic transport for tests.
     * @param ?Closure(string): list<string>                $dnsResolver   Optional DNS resolver for `SsrfGuard`.
     * @param list<string>                                  $allowedDrivers Authorized `#80 Integrations` drivers.
     */
    public function __construct(
        private ?RichMediaIntegrationProviderInterface $integrationProvider = null,
        private ReleaseFeedParser $parser = new ReleaseFeedParser(),
        ?string $cacheBaseDir = null,
        private ?Closure $httpTransport = null,
        private ?Closure $dnsResolver = null,
        private array $allowedDrivers = self::DEFAULT_ALLOWED_DRIVERS,
    ) {
        $this->cacheBaseDir = $cacheBaseDir ?? dirname(__DIR__, 7) . '/storage/cache/release_feeds';
    }

    /**
     * @param array<string, mixed> $options
     */
    public function resolveSnapshot(array $options): ?ReleaseFeedSnapshot
    {
        $resolved = $this->resolveEffectiveFeedOptions($options);
        $sourceUrl = ReleaseFeedSnapshot::sanitizeHttpsUrl((string) ($resolved['source_url'] ?? ''));
        if ($sourceUrl === '') {
            return null;
        }

        $ttl = max(
            self::MIN_CACHE_TTL,
            min(self::MAX_CACHE_TTL, (int) ($resolved['cache_ttl'] ?? self::DEFAULT_CACHE_TTL))
        );
        $driver = strtolower(trim((string) ($resolved['parser_driver'] ?? ReleaseFeedParser::DRIVER_RELEASES_JSON)));
        $preFlag = !empty($resolved['include_prereleases']) ? '1' : '0';
        $cacheHash = hash('sha256', $sourceUrl . '|' . $driver . '|' . $preFlag);
        $cached = $this->readCacheRecord($cacheHash);
        $now = time();

        if ($cached !== null && $this->isCacheFreshOrBackedOff($cached, $now)) {
            return isset($cached['snapshot']) && is_array($cached['snapshot'])
                ? ReleaseFeedSnapshot::fromArray($cached['snapshot'])
                : null;
        }

        return $this->refreshWithStampedeGuard($cacheHash, $sourceUrl, $driver, $resolved, $ttl, $cached);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function resolveEffectiveFeedOptions(array $options): array
    {
        $lookupKey = '';
        $rawIntId = $options['integration_id'] ?? null;
        if (is_numeric($rawIntId) && (int) $rawIntId > 0) {
            $lookupKey = (string) (int) $rawIntId;
        } elseif (!empty($options['integration_driver']) && is_string($options['integration_driver'])) {
            $lookupKey = trim($options['integration_driver']);
        }
        if ($lookupKey === '') {
            return $options;
        }
        $integration = $this->findAuthorizedFeedIntegration($lookupKey);
        if ($integration === null) {
            return array_merge($options, ['source_url' => '', '_api_key' => '']);
        }
        $cfg = is_array($integration['config'] ?? null) ? $integration['config'] : [];
        $integrationUrl = trim((string) ($integration['api_url'] ?? ''));
        $effectiveUrl = trim((string) ($options['source_url'] ?? '')) ?: $integrationUrl;
        $safeApiKey = $this->matchesConfiguredOrigin($effectiveUrl, $integrationUrl)
            ? (string) ($integration['api_key'] ?? '')
            : '';

        return array_merge(
            $cfg,
            array_filter($options, static fn(mixed $v): bool => $v !== null && $v !== ''),
            [
                'source_url' => $effectiveUrl,
                '_api_key'   => $safeApiKey,
            ]
        );
    }

    /** @return array<string, mixed>|null */
    private function findAuthorizedFeedIntegration(string $lookupKey): ?array
    {
        if (!ctype_digit($lookupKey) && !in_array(strtolower($lookupKey), $this->allowedDrivers, true)) {
            return null;
        }
        $integration = $this->integrationProvider instanceof SqlRichMediaIntegrationRepository
            ? $this->integrationProvider->findActiveIntegration($lookupKey, $this->allowedDrivers)
            : $this->integrationProvider?->findActiveIntegration($lookupKey);
        if ($integration === null) {
            return null;
        }
        $rowDriver = strtolower(trim((string) ($integration['driver'] ?? '')));

        return ($rowDriver === '' || in_array($rowDriver, $this->allowedDrivers, true)) ? $integration : null;
    }

    private function matchesConfiguredOrigin(string $candidateUrl, string $configuredUrl): bool
    {
        $cand = trim($candidateUrl) !== '' ? SafeUriParser::parse(trim($candidateUrl)) : null;
        $cfg = trim($configuredUrl) !== '' ? SafeUriParser::parse(trim($configuredUrl)) : null;
        if ($cand === null || $cfg === null) {
            return false;
        }
        $candScheme = strtolower((string) ($cand->scheme ?? ''));
        $cfgScheme = strtolower((string) ($cfg->scheme ?? ''));
        $candHost = strtolower((string) ($cand->host ?? ''));
        $cfgHost = strtolower((string) ($cfg->host ?? ''));

        return $candScheme === 'https'
            && $cfgScheme === 'https'
            && $candHost !== ''
            && $candHost === $cfgHost
            && ($cand->port ?? 443) === ($cfg->port ?? 443);
    }

    /**
     * @param array<string, mixed> $cached
     */
    private function isCacheFreshOrBackedOff(array $cached, int $now): bool
    {
        $expiresAt = (int) ($cached['expires_at'] ?? 0);
        $failedUntil = (int) ($cached['failed_until'] ?? 0);

        return $expiresAt > $now || $failedUntil > $now;
    }

    /**
     * @param array<string, mixed>      $resolved
     * @param array<string, mixed>|null $staleRecord
     */
    private function refreshWithStampedeGuard(
        string $cacheHash,
        string $sourceUrl,
        string $driver,
        array $resolved,
        int $ttl,
        ?array $staleRecord
    ): ?ReleaseFeedSnapshot {
        $staleSnapshot = isset($staleRecord['snapshot']) && is_array($staleRecord['snapshot'])
            ? ReleaseFeedSnapshot::fromArray($staleRecord['snapshot'])
            : null;
        $lockHandle = $this->acquireNonBlockingLock($cacheHash);
        if ($lockHandle === false) {
            return $staleSnapshot;
        }

        try {
            $body = $this->fetchPinnedHttpsBody($sourceUrl, (string) ($resolved['_api_key'] ?? ''));
            $fresh = $body !== null ? $this->parser->parse($body, $driver, $resolved) : null;
            $now = time();
            if ($fresh !== null) {
                $this->writeCacheRecord($cacheHash, [
                    'expires_at'   => $now + $ttl,
                    'failed_until' => 0,
                    'snapshot'     => $fresh->toArray(),
                ]);

                return $fresh;
            }
            $this->writeCacheRecord($cacheHash, [
                'expires_at'   => 0,
                'failed_until' => $now + self::FAILURE_BACKOFF_SECONDS,
                'snapshot'     => $staleSnapshot?->toArray(),
            ]);

            return $staleSnapshot;
        } finally {
            if (is_resource($lockHandle)) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }
    }

    private function fetchPinnedHttpsBody(string $url, string $apiKey): ?string
    {
        try {
            $pinnedCurlOptions = SsrfGuard::buildPinnedCurlOptions($url, false, $this->dnsResolver);
        } catch (InvalidArgumentException) {
            return null;
        }
        $headers = [
            'Accept: application/vnd.github+json, application/atom+xml, application/json;q=0.9',
            'User-Agent: Ammonly-ReleaseFeedWidget/1.0',
        ];
        if ($apiKey !== '' && preg_match('/[\r\n\x00]/', $apiKey) === 0) {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        if ($this->httpTransport !== null) {
            return ($this->httpTransport)($url, $headers);
        }

        return $this->executePinnedCurl($url, $pinnedCurlOptions, $headers);
    }

    /**
     * @param array<int, mixed> $pinnedCurlOptions
     * @param list<string>      $headers
     */
    private function executePinnedCurl(string $url, array $pinnedCurlOptions, array $headers): ?string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        $buffer = '';
        $options = $pinnedCurlOptions + [
            CURLOPT_HTTPHEADER        => $headers,
            CURLOPT_CONNECTTIMEOUT_MS => 1200,
            CURLOPT_TIMEOUT_MS        => 2000,
            CURLOPT_ENCODING          => '',
        ];
        $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        $options[CURLOPT_REDIR_PROTOCOLS] = 0;
        $options[CURLOPT_FOLLOWLOCATION] = false;
        $options[CURLOPT_WRITEFUNCTION] = static function (mixed ...$args) use (&$buffer): int {
            $chunk = (string) ($args[1] ?? '');
            $nextLen = strlen($buffer) + strlen($chunk);
            if ($nextLen > self::MAX_RESPONSE_BYTES) {
                return 0;
            }
            $buffer .= $chunk;

            return strlen($chunk);
        };
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return ($ok !== false && $status >= 200 && $status < 300 && $buffer !== '') ? $buffer : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readCacheRecord(string $cacheHash): ?array
    {
        if (!is_dir($this->cacheBaseDir)) {
            return null;
        }
        $path = SafeStoragePathResolver::resolve($this->cacheBaseDir, $cacheHash . '.json');
        if ($path === null) {
            return null;
        }
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function writeCacheRecord(string $cacheHash, array $record): void
    {
        if (!$this->ensureCacheDirExists()) {
            return;
        }
        $path = SafeStoragePathResolver::resolveWritable($this->cacheBaseDir, $cacheHash . '.json');
        if ($path !== null) {
            @file_put_contents($path, json_encode($record, JSON_UNESCAPED_SLASHES), LOCK_EX);
        }
    }

    /**
     * @return resource|null|false
     */
    private function acquireNonBlockingLock(string $cacheHash)
    {
        $lockPath = $this->ensureCacheDirExists()
            ? SafeStoragePathResolver::resolveWritable($this->cacheBaseDir, $cacheHash . '.lock')
            : null;
        $fp = $lockPath !== null ? @fopen($lockPath, 'c+') : false;
        if (!is_resource($fp)) {
            return null;
        }
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);

            return false;
        }

        return $fp;
    }

    private function ensureCacheDirExists(): bool
    {
        if (is_dir($this->cacheBaseDir)) {
            return true;
        }

        return @mkdir($this->cacheBaseDir, 0775, true) || is_dir($this->cacheBaseDir);
    }
}
