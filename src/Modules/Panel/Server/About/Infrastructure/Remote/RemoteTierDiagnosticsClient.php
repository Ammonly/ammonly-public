<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Infrastructure\Remote;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Cryptography\TierSignaturePayload;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\RequestTierResolver;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\About\Application\Service\RemoteTierDiagnosticsClientInterface;
use App\Modules\Panel\Server\About\Application\Service\SystemDiagnosticsServiceInterface;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Config\ApiAuthConfigLoader;
use Exception;
use InvalidArgumentException;
use RuntimeException;

/** Remote Tier Diagnostics Client. */
final readonly class RemoteTierDiagnosticsClient implements RemoteTierDiagnosticsClientInterface
{
    private const int DEFAULT_TIMEOUT_SECONDS = 4;
    private const int DEFAULT_CACHE_TTL_SECONDS = 3600;
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string SAFE_SEGMENT_PATTERN = '/^[a-z0-9_]{1,32}$/';

    /** @var callable|null */
    private mixed $httpExecutor;

    public function __construct(
        private SystemDiagnosticsServiceInterface $localDiagnostics,
        private TierTopologyService $topologyService,
        private string $basePath,
        private int $cacheTtlSeconds = self::DEFAULT_CACHE_TTL_SECONDS,
        ?callable $httpExecutor = null
    ) {
        $this->httpExecutor = $httpExecutor;
    }

    /** {@inheritdoc} */
    public function fetchDiagnostics(AppTier $tier, ?string $filterCategory = null, bool $forceRefresh = false): array
    {
        $relativeFile = $this->cacheFilePath($tier->value, $filterCategory);
        if (!$forceRefresh) {
            $cached = $this->readFromCache($relativeFile);
            if ($cached !== null) {
                return $cached;
            }
        }

        if ($tier === AppTier::from('panel')) {
            $report = $this->localDiagnostics->runDiagnostics($filterCategory, $forceRefresh);
            $report['meta'] = [
                'tier' => $tier->value, 'tier_name' => $tier->displayName(), 'is_remote' => false,
                'cached' => false, 'cached_at' => date(self::DATETIME_FORMAT),
                'target_url' => 'Local Instance (Kernel Direct)', 'server_status' => 'local',
            ];
            $this->writeCache($relativeFile, $report);

            return $report;
        }

        $report = $this->queryRemoteTierApi($tier, $filterCategory, $forceRefresh);
        if (($report['meta']['server_status'] ?? '') === 'online') {
            $this->writeCache($relativeFile, $report);
        }

        return $report;
    }

    /** {@inheritdoc} */
    public function clearCache(AppTier $tier, ?string $filterCategory = null): void
    {
        $this->invalidateCache($tier->value, $filterCategory);
    }

    /** Invalidates cached diagnostic artifacts for the given tier name and optional category. */
    public function invalidateCache(string $tierName, ?string $filterCategory = null): void
    {
        $safeTier = $this->assertSafeCacheSegment($tierName, 'tier');
        $cacheDir = $this->cacheBaseDir();
        if (!is_dir($cacheDir)) {
            return;
        }
        if ($filterCategory !== null) {
            $safePath = SafeStoragePathResolver::resolve($cacheDir, $this->cacheFilePath($safeTier, $filterCategory));
            if ($safePath !== null) {
                @unlink($safePath);
            }
            return;
        }

        foreach (glob($cacheDir . '/diagnostics_' . $safeTier . '_*.json') ?: [] as $file) {
            $safePath = SafeStoragePathResolver::resolve($cacheDir, basename($file));
            if ($safePath !== null) {
                @unlink($safePath);
            }
        }
    }

    /** Validates tier and category segments and builds a relative cache file name. */
    public function cacheFilePath(string $tierName, ?string $category = null): string
    {
        $safeTier = $this->assertSafeCacheSegment($tierName, 'tier');
        $rawCategory = ($category !== null && $category !== '') ? $category : 'all';
        $safeCategory = $this->assertSafeCacheSegment($rawCategory, 'category');

        return 'diagnostics_' . $safeTier . '_' . $safeCategory . '.json';
    }

    private function assertSafeCacheSegment(string $segment, string $label): string
    {
        $hasSeparator = str_contains($segment, '..') || str_contains($segment, '/') || str_contains($segment, '\\');
        if ($hasSeparator || preg_match(self::SAFE_SEGMENT_PATTERN, $segment) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid diagnostics cache %s segment.', $label));
        }

        return $segment;
    }

    /** @return array<string, mixed> */
    private function queryRemoteTierApi(AppTier $tier, ?string $filterCategory, bool $forceRefresh): array
    {
        $endpointUrl = $this->resolveTierEndpointUrl($tier, $filterCategory, $forceRefresh);
        if ($endpointUrl === '') {
            $msg = 'Tier endpoint URL is not configured';
            return $this->buildOfflineFallbackReport($tier, '/' . $tier->folderName(), $msg, 503);
        }
        if (!SsrfGuard::isUrlSafe($endpointUrl, allowPrivate: true)) {
            $msg = 'SSRF security policy blocked destination endpoint';
            return $this->buildOfflineFallbackReport($tier, $endpointUrl, $msg, 403);
        }

        $result = $this->executeHttpRequest($endpointUrl, self::DEFAULT_TIMEOUT_SECONDS, $tier);
        $error = $result['error'] ?? ('HTTP status ' . $result['status']);

        return $this->extractOnlineReportPayload($result, $tier, $endpointUrl)
            ?? $this->buildOfflineFallbackReport($tier, $endpointUrl, $error, $result['status']);
    }

    /**
     * @param array{status: int, body: string, error: ?string} $result
     * @return array<string, mixed>|null
     */
    private function extractOnlineReportPayload(array $result, AppTier $tier, string $endpointUrl): ?array
    {
        if ($result['status'] !== 200) {
            return null;
        }
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($result['body'], true);
        $payload = is_array($decoded) && isset($decoded['data']) && is_array($decoded['data'])
            ? $decoded['data']
            : $decoded;
        if (!is_array($payload) || !isset($payload['summary'], $payload['categories'])) {
            return null;
        }
        $payload['meta'] = [
            'tier' => $tier->value, 'tier_name' => $tier->displayName(), 'is_remote' => true,
            'cached' => false, 'cached_at' => date(self::DATETIME_FORMAT), 'target_url' => $endpointUrl,
            'server_status' => 'online',
        ];

        return $payload;
    }

    private function resolveTierEndpointUrl(AppTier $tier, ?string $filterCategory, bool $forceRefresh): string
    {
        $baseUrl = $this->resolveTierBaseUrl($tier);
        if ($baseUrl === '') {
            return '';
        }
        $cleanBase = rtrim($baseUrl, '/');
        $hasApiSuffix = str_ends_with($cleanBase, '/api/v1/' . $tier->folderName())
            || str_ends_with($cleanBase, '/api/v1');
        $endpoint = $hasApiSuffix ? $cleanBase . '/about/requirements' : $cleanBase . '/api/v1/about/requirements';
        $params = [];
        if ($filterCategory !== null && $filterCategory !== '' && $filterCategory !== 'overview') {
            $params['category'] = $this->assertSafeCacheSegment($filterCategory, 'category');
        }
        if ($forceRefresh) {
            $params['force_refresh'] = '1';
        }
        if ($params !== []) {
            return $endpoint . '?' . http_build_query($params);
        }

        return $endpoint;
    }

    private function resolveTierBaseUrl(AppTier $tier): string
    {
        $topologyUrl = $this->findTopologyUrl($tier);
        if ($topologyUrl !== null && preg_match('#^https?://#i', $topologyUrl) === 1) {
            return $topologyUrl;
        }
        if ($topologyUrl !== null && str_starts_with($topologyUrl, '/')) {
            $base = AppUrlResolver::resolveBaseUrl(null, false);
            if ($base !== '') {
                return $base . $topologyUrl;
            }
        }

        return AppUrlResolver::resolveTierUrl($tier, null, true) ?? '';
    }

    private function findTopologyUrl(AppTier $tier): ?string
    {
        foreach ($this->topologyService->listTiers() as $dto) {
            if (strtolower($dto->code) !== $tier->value) {
                continue;
            }
            if ($dto->apiBaseUrl !== '') {
                return $dto->apiBaseUrl;
            }
            return $dto->webUrl !== '' ? $dto->webUrl : null;
        }

        return null;
    }

    /** @return array{status: int, body: string, error: ?string} */
    private function executeHttpRequest(string $url, int $timeout, ?AppTier $targetTier = null): array
    {
        if (is_callable($this->httpExecutor)) {
            /** @var array{status: int, body: string, error: ?string} */
            return ($this->httpExecutor)($url, $timeout);
        }
        try {
            $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($url, allowPrivate: true);
        } catch (InvalidArgumentException $e) {
            return ['status' => 403, 'body' => '', 'error' => $e->getMessage()];
        }

        return $this->performCurlGet($url, $timeout, $pinnedOptions, $targetTier);
    }

    /**
     * @param array<int, mixed> $pinnedOptions
     * @return array{status: int, body: string, error: ?string}
     */
    private function performCurlGet(
        string $url,
        int $timeout,
        array $pinnedOptions,
        ?AppTier $targetTier = null
    ): array {
        $ch = curl_init();
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'cURL initialization failure'];
        }
        $host = strtolower(trim(SafeUriParser::extractHost($url) ?? '', '[]'));
        $isLoopbackHost = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        curl_setopt_array($ch, $pinnedOptions + [
            CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => $this->buildSignedRequestHeaders($url, $targetTier),
            CURLOPT_TIMEOUT => max(1, min($timeout, 10)), CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoopbackHost, CURLOPT_SSL_VERIFYHOST => $isLoopbackHost ? 0 : 2,
        ]);
        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        return [
            'status' => $httpCode,
            'body' => is_string($body) ? $body : '',
            'error' => $curlError !== '' ? $curlError : null,
        ];
    }

    /** @return list<string> */
    private function buildSignedRequestHeaders(string $url, ?AppTier $targetTier = null): array
    {
        $headers = ['Accept: application/json', 'User-Agent: Ammonly-Tier-Diagnostics/1.0'];
        $rawPath = SafeUriParser::extractPath($url, '/');
        $tierResolver = new RequestTierResolver();
        $pathTier = $tierResolver->resolveTierFromPath($rawPath);
        $resolvedTier = $targetTier ?? $pathTier;
        $peerKeyStore = new ClusterPeerKeyStore($this->basePath);
        $pairedBearer = $resolvedTier !== null ? $peerKeyStore->resolvePairedBearerToken($resolvedTier) : null;
        $apiToken = $pairedBearer ?? ApiAuthConfigLoader::getSystemApiToken();
        if ($apiToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiToken;
        }
        try {
            $normalizedPath = $pathTier !== null
                ? $tierResolver->stripTierPrefixFromPath($rawPath, $pathTier) : $rawPath;
            $pairedSignKey = $resolvedTier !== null ? $peerKeyStore->resolvePairedSigningKey($resolvedTier) : null;
            $keys = $pairedSignKey !== null ? [AppTier::from('panel')->value => $pairedSignKey] : [];
            $signer = new TierCryptographicSigner($keys, $peerKeyStore);
            $timestamp = time();
            $nonce = $signer->generateNonce();
            $query = SafeUriParser::extractQuery($url) ?? '';
            $sigPayload = TierSignaturePayload::fromRaw('GET', $normalizedPath, $timestamp, $nonce, '', $query);
            $headers[] = 'X-Tier-Id: ' . AppTier::from('panel')->value;
            $headers[] = 'X-Signature: ' . $signer->sign(AppTier::from('panel'), $sigPayload);
            $headers[] = 'X-Timestamp: ' . $timestamp;
            $headers[] = 'X-Nonce: ' . $nonce;
        } catch (RuntimeException $e) {
            error_log('RemoteTierDiagnosticsClient signing skipped: ' . $e->getMessage());
        }

        return $headers;
    }

    /** @return array<string, mixed> */
    private function buildOfflineFallbackReport(AppTier $tier, string $url, string $err, int $code): array
    {
        $statusNote = $code > 0 ? "HTTP {$code}: {$err}" : "Connection error: {$err}";
        $rec = "Verify that the dedicated {$tier->displayName()} server is running, the host is reachable "
            . "at {$url}, and network firewalls or reverse proxies permit incoming REST API traffic.";

        return [
            'summary' => ['total_checks' => 1, 'passed' => 0, 'warnings' => 0, 'failures' => 1, 'health_score' => 0],
            'categories' => ['remote_connectivity' => [
                'key' => 'remote_connectivity', 'icon' => 'bi bi-hdd-network',
                'label' => 'Network connectivity with dedicated tier server',
                'items' => [[
                    'category' => 'remote_connectivity', 'requirement_key' => 'remote_tier_reachable',
                    'title' => 'Remote API Server Availability (' . $tier->displayName() . ')',
                    'description' => 'REST API availability verification for node ' . $tier->displayName(),
                    'status' => 'failure', 'severity' => 'critical', 'current_value' => $statusNote,
                    'recommended_value' => 'HTTP 200 OK with valid diagnostic report',
                    'is_critical' => true, 'recommendation' => $rec,
                ]],
            ]],
            'meta' => [
                'tier' => $tier->value, 'tier_name' => $tier->displayName(), 'is_remote' => true,
                'cached' => false, 'cached_at' => date(self::DATETIME_FORMAT), 'target_url' => $url,
                'server_status' => 'offline', 'error' => $statusNote,
            ],
        ];
    }

    private function cacheBaseDir(): string
    {
        return rtrim($this->basePath, '/\\') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache';
    }

    /** @return array<string, mixed>|null */
    private function readFromCache(string $relativeFile): ?array
    {
        $safePath = SafeStoragePathResolver::resolve($this->cacheBaseDir(), $relativeFile);
        if ($safePath === null || (time() - (int) filemtime($safePath) > $this->cacheTtlSeconds)) {
            return null;
        }

        try {
            $raw = (string) file_get_contents($safePath);
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['summary'], $decoded['categories'])) {
                $decoded['meta']['cached'] = true;
                $decoded['meta']['cached_at'] = date(self::DATETIME_FORMAT, (int) filemtime($safePath));

                return $decoded;
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /** @param array<string, mixed> $report */
    private function writeCache(string $relativeFile, array $report): void
    {
        $cacheDir = $this->cacheBaseDir();
        if (!is_dir($cacheDir) && is_writable(dirname($cacheDir))) {
            mkdir($cacheDir, 0775, true);
        }
        $safeTarget = SafeStoragePathResolver::resolveWritable($cacheDir, $relativeFile);
        if ($safeTarget !== null && is_dir(dirname($safeTarget)) && is_writable(dirname($safeTarget))) {
            $encoded = json_encode($report, JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) {
                file_put_contents($safeTarget, $encoded);
            }
        }
    }
}
