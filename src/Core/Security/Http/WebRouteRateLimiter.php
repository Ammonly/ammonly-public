<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Filesystem\SafeFile;
use App\Shared\Infrastructure\Filesystem\SafeFilesystemException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Proxy-aware sliding-window rate limiter for Web, SSO, and Storefront endpoints.
 *
 * Resolves the real client IP via `ClientIpResolver` (honoring forwarding headers
 * strictly from trusted proxies) and enforces APCu with a private, lock-safe file cache
 * directory (`storage/runtime/rate_limits`) validated via `SafeStoragePathResolver`.
 *
 * @package App\Core\Security\Http
 */
final class WebRouteRateLimiter implements ResettableCacheInterface
{
    private const int MAX_BUCKETS = 2048;
    private const string FILE_PREFIX = 'rl_';

    /** @var array<string, list<int>> */
    private static array $buckets = [];

    private static ?string $storageDir = null;

    /**
     * Configures a custom directory for persistent file-backed rate-limit buckets.
     */
    public static function setStorageDir(?string $storageDir): void
    {
        self::$storageDir = $storageDir !== null && trim($storageDir) !== ''
            ? rtrim(trim($storageDir), '/\\')
            : null;
    }

    /**
     * Returns the active persistent rate-limit storage directory.
     */
    public static function getStorageDir(): string
    {
        if (self::$storageDir !== null) {
            return self::$storageDir;
        }

        $base = rtrim(InstanceConfigPaths::rootDir(), '/\\') . '/storage/runtime/rate_limits';

        return PHP_SAPI === 'cli' ? ($base . '/cli_' . (int) getmypid()) : $base;
    }

    /**
     * Clears both in-memory buckets and persistent file-cache entries in the active storage directory.
     */
    public static function reset(): void
    {
        self::$buckets = [];
        $dir = self::getStorageDir();
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }

        $files = glob($dir . '/' . self::FILE_PREFIX . '*.json');
        if (!is_array($files)) {
            return;
        }

        foreach ($files as $file) {
            $safePath = SafeStoragePathResolver::resolve($dir, basename($file));
            if ($safePath === null) {
                continue;
            }
            try {
                SafeFile::remove($safePath);
            } catch (SafeFilesystemException $e) {
                error_log('[WebRouteRateLimiter] Failed to remove rate-limit file: ' . $e->getMessage());
            }
        }
    }

    /**
     * Clears only in-memory static buckets in long-running workers, preserving persistent disk rate limits.
     */
    public static function resetMemoryState(): void
    {
        self::$buckets = [];
    }

    /**
     * Checks rate limit for the given scope and client IP, returning a 429 response when exceeded.
     */
    public static function checkOrReject(
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        string $scope,
        int $limit,
        int $windowSeconds = 60,
        bool $jsonResponse = false,
        ?ClientIpResolver $ipResolver = null,
    ): ?ResponseInterface {
        $ip = ($ipResolver ?? ClientIpResolver::fromEnvironment())->resolve($request);
        $tierPrefix = self::resolveRequestTierPrefix($request);

        return self::checkKeyOrReject(
            $responseFactory,
            $scope,
            $ip,
            $limit,
            $windowSeconds,
            $jsonResponse,
            $tierPrefix
        );
    }

    /**
     * Checks rate limit for an explicit bucket key (e.g. authenticated user ID), returning a 429 when exceeded.
     */
    public static function checkKeyOrReject(
        ResponseFactoryInterface $responseFactory,
        string $scope,
        string $bucketKey,
        int $limit,
        int $windowSeconds = 60,
        bool $jsonResponse = false,
        ?string $tierPrefix = null,
    ): ?ResponseInterface {
        $resolvedPrefix = self::normalizeTierPrefix($tierPrefix);
        $key = $resolvedPrefix . ':' . $scope . ':' . $bucketKey;
        $now = time();
        $effectiveWindow = max(1, $windowSeconds);

        if (self::isApcuActive()) {
            return self::isExceededViaApcu($key, $now, $limit, $effectiveWindow)
                ? self::createExceededResponse($responseFactory, $windowSeconds, $jsonResponse)
                : null;
        }

        return self::isExceededViaPersistentOrMemoryBucket($key, $now, $limit, $effectiveWindow)
            ? self::createExceededResponse($responseFactory, $windowSeconds, $jsonResponse)
            : null;
    }

    private static function resolveRequestTierPrefix(ServerRequestInterface $request): string
    {
        foreach (['active_tier', 'app_tier', 'request_tier', 'tier', 'scope_tier'] as $attrKey) {
            $attr = $request->getAttribute($attrKey);
            if ($attr instanceof AppTier) {
                return $attr->prefix();
            }
            if (is_string($attr) && trim($attr) !== '') {
                $tier = AppTier::tryFromProfile(trim($attr));
                if ($tier !== null) {
                    return $tier->prefix();
                }
            }
        }

        $uriPath = $request->getUri()->getPath();
        $fromPath = self::matchTierFromRequestPath($uriPath);

        return $fromPath !== null
            ? $fromPath->prefix()
            : (new TierPrefixResolver())->resolvePrefix($uriPath);
    }

    private static function matchTierFromRequestPath(string $rawPath): ?AppTier
    {
        $path = '/' . ltrim($rawPath, '/');
        foreach (AppTier::cases() as $candidate) {
            $folder = $candidate->folderName();
            if (
                $path === '/' . $folder
                || str_starts_with($path, '/' . $folder . '/')
                || $path === '/api/v1/' . $folder
                || str_starts_with($path, '/api/v1/' . $folder . '/')
                || $path === '/htmx/' . $folder
                || str_starts_with($path, '/htmx/' . $folder . '/')
            ) {
                return $candidate;
            }
        }

        return null;
    }

    private static function normalizeTierPrefix(?string $tierPrefix): string
    {
        $trimmed = strtolower(trim((string) ($tierPrefix ?? '')));
        if ($trimmed !== '') {
            $normalized = rtrim($trimmed, '_') . '_';
            if (TierRegistry::isValidPrefix($normalized) || preg_match('/^t[1-9]\d*_$/', $normalized) === 1) {
                return $normalized;
            }
        }

        return (new TierPrefixResolver())->resolvePrefix();
    }

    private static function isApcuActive(): bool
    {
        return PHP_SAPI !== 'cli' && function_exists('apcu_enabled') && apcu_enabled();
    }

    private static function isExceededViaApcu(string $key, int $now, int $limit, int $windowSeconds): bool
    {
        $windowKey = 'ammonly:web_rl:' . $key . ':' . intdiv($now, $windowSeconds);
        $ok = false;
        $count = apcu_inc($windowKey, 1, $ok, $windowSeconds);

        return $ok && is_int($count) && $count > $limit;
    }

    private static function isExceededViaPersistentOrMemoryBucket(
        string $key,
        int $now,
        int $limit,
        int $windowSeconds
    ): bool {
        $fileVerdict = self::tryCheckAndPersistFileBucket($key, $now, $limit, $windowSeconds);
        if ($fileVerdict !== null) {
            return $fileVerdict;
        }

        return self::checkInMemoryBucket($key, $now, $limit, $windowSeconds);
    }

    private static function tryCheckAndPersistFileBucket(
        string $key,
        int $now,
        int $limit,
        int $windowSeconds
    ): ?bool {
        $safePath = self::resolveWritableBucketPath($key);
        $fp = $safePath !== null ? self::openBucketStream($safePath) : false;

        return $fp !== false
            ? self::evaluateLockedBucketStream($fp, $key, $now, $limit, $windowSeconds)
            : null;
    }

    private static function resolveWritableBucketPath(string $key): ?string
    {
        $dir = self::getStorageDir();
        if (is_link($dir)) {
            return null;
        }

        try {
            SafeDirectory::ensure($dir, 0700);
        } catch (SafeFilesystemException $e) {
            error_log('[WebRouteRateLimiter] Storage directory unavailable: ' . $e->getMessage());
            return null;
        }

        $fileName = self::FILE_PREFIX . hash('sha256', $key) . '.json';

        return SafeStoragePathResolver::resolveWritable($dir, $fileName);
    }

    /**
     * @return resource|false
     */
    private static function openBucketStream(string $safePath): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return fopen($safePath, 'c+b');
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param resource $fp
     */
    private static function evaluateLockedBucketStream(
        mixed $fp,
        string $key,
        int $now,
        int $limit,
        int $windowSeconds
    ): ?bool {
        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            return null;
        }

        $cutoff = $now - $windowSeconds;
        $raw = stream_get_contents($fp);
        $decoded = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : [];
        $persisted = is_array($decoded) ? $decoded : [];
        $hits = self::pruneTimestamps($persisted, $cutoff);

        $exceeded = count($hits) >= $limit;
        if (!$exceeded) {
            $hits[] = $now;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($hits));
            fflush($fp);
        }

        flock($fp, LOCK_UN);
        fclose($fp);
        BoundedLruMap::put(self::$buckets, $key, $hits, self::MAX_BUCKETS, self::class);

        return $exceeded;
    }

    /**
     * @param array<int, mixed> $timestamps
     * @return list<int>
     */
    private static function pruneTimestamps(array $timestamps, int $cutoff): array
    {
        $valid = [];
        foreach ($timestamps as $ts) {
            if (is_int($ts) && $ts > $cutoff) {
                $valid[] = $ts;
            }
        }
        sort($valid);

        return $valid;
    }

    private static function checkInMemoryBucket(string $key, int $now, int $limit, int $windowSeconds): bool
    {
        $cutoff = $now - $windowSeconds;
        $hits = array_values(array_filter(
            self::$buckets[$key] ?? [],
            static fn(int $ts): bool => $ts > $cutoff
        ));

        if (count($hits) >= $limit) {
            return true;
        }

        $hits[] = $now;
        BoundedLruMap::put(self::$buckets, $key, $hits, self::MAX_BUCKETS, self::class);

        return false;
    }

    private static function createExceededResponse(
        ResponseFactoryInterface $responseFactory,
        int $windowSeconds,
        bool $jsonResponse,
    ): ResponseInterface {
        $response = $responseFactory->createResponse(429)
            ->withHeader('Retry-After', (string) $windowSeconds);

        if ($jsonResponse) {
            $response->getBody()->write((string) json_encode([
                'status'  => 'error',
                'message' => 'Rate limit exceeded. Please try again later.',
            ], JSON_THROW_ON_ERROR));

            return $response->withHeader('Content-Type', 'application/json');
        }

        $response->getBody()->write('Too Many Requests. Please try again later.');

        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
}
