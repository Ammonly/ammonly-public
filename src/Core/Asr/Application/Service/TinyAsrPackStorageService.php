<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asr\Domain\Catalog\TinyAsrPackCatalog;
use App\Core\Asr\Domain\Exception\TinyAsrException;
use App\Core\Security\Http\SsrfPinnedHttpClient;
use App\Core\Security\Path\SafeStoragePathResolver;
use Closure;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Sandboxed filesystem manager and SSRF-pinned downloader for TinyASR model archives (`storage/asr/tinyasr`).
 *
 * @package App\Core\Asr\Application\Service
 */
final readonly class TinyAsrPackStorageService
{
    private const string RELATIVE_STORAGE_DIR = '/storage/asr/tinyasr';
    private const int MAX_PACK_BYTES = 48_000_000;
    private const int DOWNLOAD_TIMEOUT_SECONDS = 180;
    private const int MAX_REDIRECT_HOPS = 3;
    private const string GZIP_MAGIC = "\x1f\x8b";
    private const string ERR_STORAGE_WRITE = 'TINYASR_STORAGE_WRITE_ERROR';

    private string $storageDir;
    private ?string $seedCacheDir;

    public function __construct(
        string $rootDir,
        ?string $seedCacheDir = null,
        private ?Closure $dnsResolver = null,
        private ?Closure $httpTransport = null,
    ) {
        $this->storageDir = rtrim($rootDir, '/\\') . self::RELATIVE_STORAGE_DIR;
        $envCache = getenv('AMMONLY_ASR_CACHE_DIR');
        $resolvedCache = $seedCacheDir ?? (is_string($envCache) && trim($envCache) !== '' ? trim($envCache) : null);
        $this->seedCacheDir = $resolvedCache !== null ? rtrim($resolvedCache, '/\\') : null;
    }

    public function getStorageDirectory(): string
    {
        return $this->storageDir;
    }

    public function isPackInstalled(string $fileName): bool
    {
        $meta = TinyAsrPackCatalog::findPack($fileName);
        $safePath = $meta !== null ? SafeStoragePathResolver::resolve($this->storageDir, $meta['file']) : null;

        return $meta !== null && $safePath !== null && is_file($safePath) && filesize($safePath) === $meta['bytes'];
    }

    public function verifyInstalledPackSha256(string $fileName): bool
    {
        $meta = TinyAsrPackCatalog::findPack($fileName);
        $safePath = ($meta !== null && $this->isPackInstalled($meta['file']))
            ? SafeStoragePathResolver::resolve($this->storageDir, $meta['file'])
            : null;
        if ($meta === null || $safePath === null) {
            return false;
        }
        $actualSha = hash_file('sha256', $safePath);

        return is_string($actualSha) && hash_equals($meta['sha256'], strtolower($actualSha));
    }

    /** @return list<string> */
    public function listInstalledPacks(): array
    {
        $installed = [];
        foreach (array_keys(TinyAsrPackCatalog::allPacks()) as $file) {
            if ($this->isPackInstalled($file)) {
                $installed[] = $file;
            }
        }

        return $installed;
    }

    public function resolveVerifiedPackPath(string $fileName): ?string
    {
        $meta = TinyAsrPackCatalog::findPack($fileName);
        if ($meta === null || !$this->isPackInstalled($meta['file'])) {
            return null;
        }

        return SafeStoragePathResolver::resolve($this->storageDir, $meta['file']);
    }

    /**
     * @return array{file: string, bytes: int, sha256: string, cached: bool}
     */
    public function downloadAndVerifyPack(string $baseUrl, string $fileName): array
    {
        $meta = $this->requireCatalogPack($fileName);
        $canonical = $meta['file'];
        $isCached = $this->verifyInstalledPackSha256($canonical)
            || $this->tryRestoreFromSeedCache($canonical, $meta['bytes'], $meta['sha256']);
        if ($isCached) {
            return ['file' => $canonical, 'bytes' => $meta['bytes'], 'sha256' => $meta['sha256'], 'cached' => true];
        }

        $cleanBase = rtrim(trim($baseUrl), '/');
        if ($cleanBase === '' || !str_starts_with(strtolower($cleanBase), 'https://')) {
            throw new TinyAsrException(
                'A valid HTTPS repository URL is required in Endpoint URL to download TinyASR packs.',
                'TINYASR_INVALID_BASE_URL',
                422
            );
        }

        $binary = $this->fetchFollowingSafeRedirects($cleanBase . '/' . $canonical);
        $this->persistVerifiedBinary($canonical, $binary, $meta['bytes'], $meta['sha256']);
        $this->populateSeedCache($canonical, $binary);

        return ['file' => $canonical, 'bytes' => $meta['bytes'], 'sha256' => $meta['sha256'], 'cached' => false];
    }

    /**
     * @return array{completed: bool, file: string, bytes: int, sha256: string}
     */
    public function appendChunkAndFinalizeIfComplete(
        string $fileName,
        int $chunkIndex,
        int $totalChunks,
        string $chunkBase64,
    ): array {
        $meta = $this->requireCatalogPack($fileName);
        $canonical = $meta['file'];
        if ($chunkIndex < 0 || $totalChunks < 1 || $chunkIndex >= $totalChunks) {
            throw new TinyAsrException('Invalid chunk sequence bounds.', 'TINYASR_INVALID_CHUNK_BOUNDS', 422);
        }
        $decoded = base64_decode($chunkBase64, true);
        if (!is_string($decoded) || $decoded === '') {
            throw new TinyAsrException('Invalid Base64 chunk payload.', 'TINYASR_INVALID_BASE64', 422);
        }

        $this->ensureStorageDirectoryExists();
        $partPath = SafeStoragePathResolver::resolveWritable($this->storageDir, $canonical . '.part');
        if ($partPath === null) {
            throw new TinyAsrException('Unsafe storage path.', 'TINYASR_UNSAFE_PATH', 400);
        }
        if ($chunkIndex > 0 && !is_file($partPath)) {
            throw new TinyAsrException('Missing preceding upload chunk.', 'TINYASR_MISSING_CHUNK', 409);
        }
        $flags = $chunkIndex === 0 ? LOCK_EX : (FILE_APPEND | LOCK_EX);
        if (file_put_contents($partPath, $decoded, $flags) === false) {
            throw new TinyAsrException('Failed to write upload chunk to storage.', self::ERR_STORAGE_WRITE, 500);
        }
        clearstatcache(true, $partPath);
        if (filesize($partPath) > self::MAX_PACK_BYTES) {
            @unlink($partPath);
            throw new TinyAsrException('Uploaded pack exceeds size limit.', 'TINYASR_PACK_TOO_LARGE', 413);
        }

        return $chunkIndex < $totalChunks - 1
            ? ['completed' => false, 'file' => $canonical, 'bytes' => 0, 'sha256' => '']
            : $this->finalizeUploadedPartFile($partPath, $canonical, $meta['bytes'], $meta['sha256']);
    }

    public function deletePack(string $fileName): bool
    {
        $meta = $this->requireCatalogPack($fileName);
        $safePath = SafeStoragePathResolver::resolve($this->storageDir, $meta['file']);

        return $safePath !== null && is_file($safePath) && @unlink($safePath);
    }

    /**
     * @return array{
     *     file: string, label: string, bytes: int, mb: float, sha256: string, languages: list<string>, isCore: bool
     * }
     */
    private function requireCatalogPack(string $fileName): array
    {
        $meta = TinyAsrPackCatalog::findPack($fileName);
        if ($meta === null) {
            throw new TinyAsrException(
                sprintf('Unsupported TinyASR pack file "%s".', $fileName),
                'TINYASR_UNKNOWN_PACK',
                422
            );
        }

        return $meta;
    }

    private function fetchFollowingSafeRedirects(string $initialUrl): string
    {
        $client = new SsrfPinnedHttpClient(
            allowPrivate: false,
            timeoutSeconds: self::DOWNLOAD_TIMEOUT_SECONDS,
            maxResponseBytes: self::MAX_PACK_BYTES,
            dnsResolver: $this->dnsResolver,
            transport: $this->httpTransport,
        );

        $currentUrl = $initialUrl;
        for ($hop = 0; $hop <= self::MAX_REDIRECT_HOPS; $hop++) {
            try {
                $response = $client->get($currentUrl, ['Accept' => 'application/octet-stream']);
            } catch (InvalidArgumentException|UnexpectedValueException $e) {
                throw new TinyAsrException(
                    'Failed to download TinyASR pack safely: ' . $e->getMessage(),
                    'TINYASR_DOWNLOAD_FAILED',
                    502
                );
            }
            $status = $response['status'];
            if ($status >= 200 && $status < 300) {
                return $response['body'];
            }
            if (!in_array($status, [301, 302, 303, 307, 308], true)) {
                throw new TinyAsrException(
                    sprintf('Upstream model repository returned HTTP %d.', $status),
                    'TINYASR_UPSTREAM_HTTP_ERROR',
                    502
                );
            }
            $currentUrl = $this->resolveSafeHttpsRedirectUrl(
                $currentUrl,
                trim((string) ($response['headers']['location'] ?? ''))
            );
        }

        throw new TinyAsrException('Too many HTTP redirects from model repository.', 'TINYASR_TOO_MANY_REDIRECTS', 502);
    }

    private function resolveSafeHttpsRedirectUrl(string $previousUrl, string $location): string
    {
        if ($location === '') {
            throw new TinyAsrException('Redirect response missing Location header.', 'TINYASR_BAD_REDIRECT', 502);
        }
        if (str_starts_with($location, '/')) {
            $scheme = (string) parse_url($previousUrl, PHP_URL_SCHEME);
            $host = (string) parse_url($previousUrl, PHP_URL_HOST);
            $port = parse_url($previousUrl, PHP_URL_PORT);
            $location = $scheme . '://' . $host . (is_int($port) ? ':' . $port : '') . $location;
        }
        if (!str_starts_with(strtolower($location), 'https://')) {
            throw new TinyAsrException(
                'Non-HTTPS redirect blocked by security policy.',
                'TINYASR_INSECURE_REDIRECT',
                502
            );
        }

        return $location;
    }

    private function persistVerifiedBinary(string $file, string $binary, int $bytes, string $sha256): void
    {
        if (strlen($binary) !== $bytes || !str_starts_with($binary, self::GZIP_MAGIC)) {
            throw new TinyAsrException(
                sprintf('Pack "%s" failed binary size or gzip header verification.', $file),
                'TINYASR_INTEGRITY_MISMATCH',
                422
            );
        }
        if (!hash_equals($sha256, strtolower(hash('sha256', $binary)))) {
            throw new TinyAsrException(
                sprintf('Pack "%s" failed SHA-256 cryptographic verification.', $file),
                'TINYASR_SHA256_MISMATCH',
                422
            );
        }

        $this->ensureStorageDirectoryExists();
        $tmpName = $file . '.tmp.' . bin2hex(random_bytes(4));
        $tmpPath = SafeStoragePathResolver::resolveWritable($this->storageDir, $tmpName);
        $finalPath = SafeStoragePathResolver::resolveWritable($this->storageDir, $file);
        if ($tmpPath === null || $finalPath === null) {
            throw new TinyAsrException('Unsafe storage destination.', 'TINYASR_UNSAFE_PATH', 400);
        }
        if (file_put_contents($tmpPath, $binary, LOCK_EX) === false || !@rename($tmpPath, $finalPath)) {
            @unlink($tmpPath);
            throw new TinyAsrException('Failed to persist verified TinyASR pack.', self::ERR_STORAGE_WRITE, 500);
        }
    }

    /**
     * @return array{completed: bool, file: string, bytes: int, sha256: string}
     */
    private function finalizeUploadedPartFile(string $partPath, string $file, int $bytes, string $sha256): array
    {
        clearstatcache(true, $partPath);
        $size = is_file($partPath) ? (int) filesize($partPath) : 0;
        $head = is_file($partPath) ? (string) file_get_contents($partPath, false, null, 0, 2) : '';
        $actualSha = is_file($partPath) ? (string) hash_file('sha256', $partPath) : '';

        if ($size !== $bytes || $head !== self::GZIP_MAGIC || !hash_equals($sha256, strtolower($actualSha))) {
            @unlink($partPath);
            throw new TinyAsrException(
                sprintf('Uploaded pack "%s" failed SHA-256 or gzip verification.', $file),
                'TINYASR_SHA256_MISMATCH',
                422
            );
        }

        $finalPath = SafeStoragePathResolver::resolveWritable($this->storageDir, $file);
        if ($finalPath === null || !@rename($partPath, $finalPath)) {
            @unlink($partPath);
            throw new TinyAsrException('Failed to finalize uploaded TinyASR pack.', self::ERR_STORAGE_WRITE, 500);
        }

        return ['completed' => true, 'file' => $file, 'bytes' => $bytes, 'sha256' => $sha256];
    }

    private function tryRestoreFromSeedCache(string $file, int $bytes, string $sha256): bool
    {
        $cachedPath = ($this->seedCacheDir !== null && is_dir($this->seedCacheDir))
            ? SafeStoragePathResolver::resolve($this->seedCacheDir, $file)
            : null;
        if ($cachedPath === null || !is_file($cachedPath) || filesize($cachedPath) !== $bytes) {
            return false;
        }
        $sha = hash_file('sha256', $cachedPath);
        $binary = (is_string($sha) && hash_equals($sha256, strtolower($sha)))
            ? file_get_contents($cachedPath)
            : false;
        if (!is_string($binary)) {
            return false;
        }
        $this->persistVerifiedBinary($file, $binary, $bytes, $sha256);

        return true;
    }

    private function populateSeedCache(string $file, string $binary): void
    {
        if ($this->seedCacheDir === null) {
            return;
        }
        if (!is_dir($this->seedCacheDir)) {
            @mkdir($this->seedCacheDir, 0750, true);
        }
        $cacheDest = SafeStoragePathResolver::resolveWritable($this->seedCacheDir, $file);
        if ($cacheDest !== null && !is_file($cacheDest)) {
            @file_put_contents($cacheDest, $binary, LOCK_EX);
        }
    }

    private function ensureStorageDirectoryExists(): void
    {
        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0750, true) && !is_dir($this->storageDir)) {
            throw new TinyAsrException('Unable to create TinyASR storage directory.', 'TINYASR_STORAGE_DIR_ERROR', 500);
        }
    }
}
