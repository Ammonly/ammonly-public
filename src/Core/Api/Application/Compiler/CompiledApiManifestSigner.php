<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Path\SafeStoragePathResolver;
use InvalidArgumentException;

/**
 * Signs, verifies, and atomically persists compiled API manifests (`0600`) as non-executable
 * HMAC-authenticated JSON payloads validated inside sandboxed cache roots via SafeStoragePathResolver.
 */
final class CompiledApiManifestSigner implements ResettableCacheInterface
{
    private const string SIG_PREFIX = 'tuf-hmac-sha256:';
    private const string FILE_HEADER_PREFIX = '<?php /* AMMONLY-TUF-JSON-HMAC:';
    private const string FILE_HEADER_SUFFIX = " */ exit; ?>\n";
    private const string FILE_HEADER_REGEX = '/\A<\?php \/\* AMMONLY-TUF-JSON-HMAC:([a-f0-9]{64}) \*\/ exit; \?>\n/';
    private const int HEADER_TOTAL_LEN = 108;
    private const int MAX_HYDRATED_CACHE = 16;
    private static ?string $ephemeralFallbackKey = null;
    /** @var array<string, object> */
    private static array $hydratedCache = [];
    /** @var array<string, string> */
    private static array $verifiedStatDigests = [];
    private readonly string $signingKey;
    private readonly ?string $allowedBaseDir;

    public static function resetMemoryState(): void
    {
        self::$hydratedCache = [];
        self::$verifiedStatDigests = [];
    }

    public function __construct(?string $signingKey = null, ?string $allowedBaseDir = null)
    {
        $this->allowedBaseDir = ($allowedBaseDir !== null && trim($allowedBaseDir) !== '')
            ? rtrim(str_replace('\\', '/', trim($allowedBaseDir)), '/')
            : null;
        $this->signingKey = $this->resolveSigningKey($signingKey);
    }

    public function signPayload(array $unsignedPayload): string
    {
        return self::SIG_PREFIX . hash_hmac('sha256', $this->canonicalize($unsignedPayload), $this->signingKey);
    }

    /** @param array<string, mixed> $unsignedPayload */
    public function verifyPayload(array $unsignedPayload, string $signature, ?int $now = null): bool
    {
        $expiresAt = (int) ($unsignedPayload['expires_at'] ?? 0);

        return str_starts_with($signature, self::SIG_PREFIX)
            && $expiresAt > ($now ?? time())
            && hash_equals($this->signPayload($unsignedPayload), $signature);
    }

    /**
     * @param array<string, mixed> $unsignedPayload
     * @throws InvalidArgumentException When targetPath escapes allowed cache roots.
     */
    public function writeSignedPhpFile(string $targetPath, array $unsignedPayload): string
    {
        $safeTarget = $this->resolveSafeTargetPath($targetPath, true);
        if ($safeTarget === null) {
            error_log('[CompiledApiManifestSigner] Rejected unsafe manifest target path: ' . $targetPath);
            throw new InvalidArgumentException('Manifest target path must reside within an allowed cache directory.');
        }
        $signature = $this->signPayload($unsignedPayload);
        $exportData = [...$unsignedPayload, 'signature' => $signature];
        $jsonBody = (string) json_encode(
            $exportData,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        $fileContent = self::FILE_HEADER_PREFIX . hash_hmac('sha256', $jsonBody, $this->signingKey)
            . self::FILE_HEADER_SUFFIX . $jsonBody;
        $tmpFile = dirname($safeTarget) . DIRECTORY_SEPARATOR . '.manifest_' . bin2hex(random_bytes(6)) . '.tmp';

        return $this->persistAtomically($tmpFile, $safeTarget, $fileContent) ? $signature : '';
    }

    /** @return array<string, mixed>|null */
    public function loadVerifiedPhpFile(string $targetPath, ?int $now = null): ?array
    {
        $safeTarget = $this->resolveSafeTargetPath($targetPath, false);
        $rawBytes = ($safeTarget !== null && is_file($safeTarget) && is_readable($safeTarget))
            ? file_get_contents($safeTarget)
            : false;

        return is_string($rawBytes) ? $this->verifyAndDecodeRawManifest($rawBytes, $now) : null;
    }

    /**
     * Verifies outer HMAC-SHA256 file integrity and returns a cached or freshly hydrated manifest object.
     *
     * @param callable(array<string, mixed>): object $hydrator
     * @param callable(object): bool                 $freshnessCheck
     */
    public function loadOrHydrateVerifiedObject(
        string $targetPath,
        ?int $now,
        callable $hydrator,
        callable $freshnessCheck,
    ): ?object {
        $safeTarget = $this->resolveSafeTargetPath($targetPath, false);
        if ($safeTarget === null || !is_file($safeTarget) || !is_readable($safeTarget)) {
            return null;
        }
        $statKey = $this->resolveFastStatKey($safeTarget);
        $fastHit = $this->findFastCachedObject($statKey, $freshnessCheck);
        if ($fastHit !== null) {
            return $fastHit;
        }

        return $this->verifyDecodeAndCacheObject($safeTarget, $statKey, $now, $hydrator, $freshnessCheck);
    }

    /** @param callable(object): bool $freshnessCheck */
    private function findFastCachedObject(?string $statKey, callable $freshnessCheck): ?object
    {
        $digest = $statKey !== null ? (self::$verifiedStatDigests[$statKey] ?? null) : null;
        $obj = $digest !== null ? (self::$hydratedCache[$digest] ?? null) : null;

        return $obj !== null && $freshnessCheck($obj) ? $obj : null;
    }

    /**
     * @param callable(array<string, mixed>): object $hydrator
     * @param callable(object): bool                 $freshnessCheck
     */
    private function verifyDecodeAndCacheObject(
        string $safeTarget,
        ?string $statKey,
        ?int $now,
        callable $hydrator,
        callable $freshnessCheck,
    ): ?object {
        $rawBytes = file_get_contents($safeTarget);
        $parts = is_string($rawBytes) ? $this->extractVerifiedHeaderAndBody($rawBytes) : null;
        if ($parts === null) {
            return null;
        }
        $digest = hash_hmac('sha256', $safeTarget . ':' . $parts[0], $this->signingKey);
        if ($statKey !== null) {
            self::$verifiedStatDigests[$statKey] = $digest;
        }
        $memOrApcu = $this->findDigestOrApcuObject($digest, $freshnessCheck);
        if ($memOrApcu !== null) {
            return $memOrApcu;
        }
        $decoded = $this->verifyAndDecodeRawManifest((string) $rawBytes, $now);
        $hydrated = $decoded !== null ? $hydrator($decoded) : null;
        $validHydrated = ($hydrated !== null && $freshnessCheck($hydrated)) ? $hydrated : null;
        if ($validHydrated !== null && $decoded !== null) {
            $this->storeVerifiedHydratedObject($digest, $validHydrated, $decoded, $now);
        }

        return $validHydrated;
    }

    /** @param callable(object): bool $freshnessCheck */
    private function findDigestOrApcuObject(string $digest, callable $freshnessCheck): ?object
    {
        if (isset(self::$hydratedCache[$digest]) && $freshnessCheck(self::$hydratedCache[$digest])) {
            return self::$hydratedCache[$digest];
        }
        if (function_exists('apcu_fetch') && function_exists('apcu_enabled') && apcu_enabled()) {
            $ok = false;
            $cachedObj = apcu_fetch('ammonly_mf_obj_v1:' . $digest, $ok);
            if ($ok && is_object($cachedObj) && $freshnessCheck($cachedObj)) {
                $this->rememberHydrated($digest, $cachedObj);
                return $cachedObj;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $decoded */
    private function storeVerifiedHydratedObject(string $digest, object $hydrated, array $decoded, ?int $now): void
    {
        $this->rememberHydrated($digest, $hydrated);
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $ttl = max(1, min(3600, ((int) ($decoded['expires_at'] ?? 0)) - ($now ?? time())));
            apcu_store('ammonly_mf_obj_v1:' . $digest, $hydrated, $ttl);
        }
    }

    private function resolveFastStatKey(string $safeTarget): ?string
    {
        if (PHP_SAPI === 'cli') {
            return null;
        }
        $st = stat($safeTarget);
        $hdr = file_get_contents($safeTarget, false, null, 0, self::HEADER_TOTAL_LEN);
        if (!is_array($st) || !is_string($hdr) || strlen($hdr) < self::HEADER_TOTAL_LEN) {
            return null;
        }

        return "{$safeTarget}:{$st['ino']}:{$st['mtime']}:{$st['ctime']}:{$st['size']}:" . substr($hdr, 31, 64);
    }

    /** @return array{0: string, 1: string}|null */
    private function extractVerifiedHeaderAndBody(string $rawBytes): ?array
    {
        if (
            strlen($rawBytes) <= self::HEADER_TOTAL_LEN
            || preg_match(self::FILE_HEADER_REGEX, substr($rawBytes, 0, self::HEADER_TOTAL_LEN), $m) !== 1
        ) {
            return null;
        }
        $hmac = $m[1];
        $body = substr($rawBytes, self::HEADER_TOTAL_LEN);

        return hash_equals(hash_hmac('sha256', $body, $this->signingKey), $hmac) ? [$hmac, $body] : null;
    }

    private function rememberHydrated(string $digest, object $manifest): void
    {
        unset(self::$hydratedCache[$digest]);
        if (count(self::$hydratedCache) >= self::MAX_HYDRATED_CACHE) {
            $oldest = array_key_first(self::$hydratedCache);
            if ($oldest !== null) {
                unset(self::$hydratedCache[$oldest]);
            }
        }
        self::$hydratedCache[$digest] = $manifest;
    }

    /** @return array<string, mixed>|null */
    private function verifyAndDecodeRawManifest(string $rawBytes, ?int $now): ?array
    {
        $parts = $this->extractVerifiedHeaderAndBody($rawBytes);
        if ($parts === null) {
            return null;
        }

        /** @var mixed $loaded */
        $loaded = json_decode($parts[1], true);
        if (!is_array($loaded)) {
            return null;
        }
        $signature = isset($loaded['signature']) && is_string($loaded['signature']) ? $loaded['signature'] : '';
        $unsigned = $loaded;
        unset($unsigned['signature']);

        return $this->verifyPayload($unsigned, $signature, $now) ? $loaded : null;
    }

    private function persistAtomically(string $tmpFile, string $safeTarget, string $fileContent): bool
    {
        if (!is_writable(dirname($safeTarget)) || file_put_contents($tmpFile, $fileContent, LOCK_EX) === false) {
            error_log('[CompiledApiManifestSigner] Failed writing temporary manifest file: ' . $tmpFile);
            return false;
        }
        chmod($tmpFile, 0600);
        if (!rename($tmpFile, $safeTarget)) {
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }
            error_log('[CompiledApiManifestSigner] Atomic rename failed for manifest: ' . $safeTarget);
            return false;
        }
        chmod($safeTarget, 0600);
        return true;
    }

    private function resolveSafeTargetPath(string $targetPath, bool $forWrite): ?string
    {
        $invalid = str_contains($targetPath, "\0")
            || trim($targetPath) === ''
            || preg_match('#(?:^|[\\\\/])\.\.(?:[\\\\/]|$)#', $targetPath) === 1;
        if ($invalid) {
            return null;
        }
        foreach ($this->allowedCacheRoots() as $root) {
            $resolved = $this->resolveWithinRoot($root, $targetPath, $forWrite);
            if ($resolved !== null) {
                return $resolved;
            }
        }
        return null;
    }

    /** @return list<string> */
    private function allowedCacheRoots(): array
    {
        if ($this->allowedBaseDir !== null) {
            return [$this->allowedBaseDir];
        }
        return [
            rtrim(str_replace('\\', '/', dirname(__DIR__, 5) . '/storage/cache'), '/'),
            rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/'),
        ];
    }

    private function resolveWithinRoot(string $root, string $targetPath, bool $forWrite): ?string
    {
        $realRoot = realpath($root);
        if ($realRoot === false && $forWrite && (mkdir($root, 0700, true) || is_dir($root))) {
            $realRoot = realpath($root);
        }
        $relative = $realRoot !== false ? $this->extractRelativePath($root, $realRoot, $targetPath) : null;
        $dirBad = $forWrite && $realRoot !== false && $relative !== null
            && !$this->ensureRelativeParentDir($realRoot, $relative);
        if ($realRoot === false || $relative === null || $dirBad) {
            return null;
        }
        return $forWrite
            ? SafeStoragePathResolver::resolveWritable($realRoot, $relative)
            : SafeStoragePathResolver::resolve($realRoot, $relative);
    }

    private function extractRelativePath(string $rawRoot, string $realRoot, string $targetPath): ?string
    {
        $normTarget = str_replace('\\', '/', $targetPath);
        $candidates = array_values(array_unique([
            rtrim(str_replace('\\', '/', $realRoot), '/'),
            rtrim(str_replace('\\', '/', $rawRoot), '/'),
        ]));
        $ci = DIRECTORY_SEPARATOR === '\\';
        foreach ($candidates as $prefix) {
            $withSlash = $prefix . '/';
            $ok = $ci
                ? str_starts_with(strtolower($normTarget), strtolower($withSlash))
                : str_starts_with($normTarget, $withSlash);
            if ($ok) {
                $rel = substr($normTarget, strlen($withSlash));
                return $rel !== '' ? $rel : null;
            }
        }
        return null;
    }

    private function ensureRelativeParentDir(string $realRoot, string $relative): bool
    {
        $segments = explode('/', str_replace('\\', '/', $relative));
        array_pop($segments);
        $current = rtrim($realRoot, DIRECTORY_SEPARATOR);
        foreach ($segments as $seg) {
            $bad = $seg === '' || $seg === '.' || $seg === '..' || str_contains($seg, ':');
            $current .= DIRECTORY_SEPARATOR . $seg;
            $missing = !$bad && !is_dir($current)
                && (!is_writable(dirname($current)) || (!mkdir($current, 0700) && !is_dir($current)));
            if ($bad || is_link($current) || $missing) {
                return false;
            }
        }
        return true;
    }

    private function resolveSigningKey(?string $signingKey): string
    {
        if ($signingKey !== null && trim($signingKey) !== '') {
            return trim($signingKey);
        }
        $keys = ['AMMONLY_MANIFEST_SIGNING_KEY', 'AMMONLY_APP_KEY', 'APP_KEY', 'AMMONLY_APP_SECRET'];
        $resolved = AppSecretKeyResolver::resolveMasterKey($keys);
        if ($resolved !== null && trim($resolved) !== '') {
            return trim($resolved);
        }
        self::$ephemeralFallbackKey ??= bin2hex(random_bytes(32));
        return self::$ephemeralFallbackKey;
    }

    /** @param array<string, mixed> $data */
    private function canonicalize(array $data): string
    {
        $sorted = $this->sortRecursive($data);

        return (string) json_encode($sorted, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param array<int|string, mixed> $input @return array<int|string, mixed> */
    private function sortRecursive(array $input): array
    {
        if (!array_is_list($input)) {
            ksort($input);
        }
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $input[$key] = $this->sortRecursive($value);
            }
        }

        return $input;
    }
}
