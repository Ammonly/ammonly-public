<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Path\SafeStoragePathResolver;
use InvalidArgumentException;

/**
 * Signs, verifies, and atomically persists compiled API manifests (`0600`) as non-executable
 * HMAC-authenticated JSON payloads validated inside sandboxed cache roots via SafeStoragePathResolver.
 *
 * @package App\Core\Api\Application\Compiler
 */
final class CompiledApiManifestSigner
{
    private const string SIG_PREFIX = 'tuf-hmac-sha256:';
    private const string FILE_HEADER_PREFIX = '<?php /* AMMONLY-TUF-JSON-HMAC:';
    private const string FILE_HEADER_SUFFIX = " */ exit; ?>\n";
    private const string FILE_HEADER_REGEX = '/^<\?php \/\* AMMONLY-TUF-JSON-HMAC:([a-f0-9]{64}) \*\/ '
        . 'exit; \?>\n(.*)$/s';
    private static ?string $ephemeralFallbackKey = null;

    private readonly string $signingKey;
    private readonly ?string $allowedBaseDir;

    public function __construct(?string $signingKey = null, ?string $allowedBaseDir = null)
    {
        $this->allowedBaseDir = ($allowedBaseDir !== null && trim($allowedBaseDir) !== '')
            ? rtrim(str_replace('\\', '/', trim($allowedBaseDir)), '/')
            : null;
        $this->signingKey = $this->resolveSigningKey($signingKey);
    }

    /**
     * Computes deterministic integrity signature over an unsigned manifest payload.
     *
     * @param array<string, mixed> $unsignedPayload
     */
    public function signPayload(array $unsignedPayload): string
    {
        $canonical = $this->canonicalize($unsignedPayload);

        return self::SIG_PREFIX . hash_hmac('sha256', $canonical, $this->signingKey);
    }

    /**
     * Verifies cryptographic signature and anti-freeze expiration window.
     *
     * @param array<string, mixed> $unsignedPayload
     */
    public function verifyPayload(array $unsignedPayload, string $signature, ?int $now = null): bool
    {
        if (!str_starts_with($signature, self::SIG_PREFIX)) {
            return false;
        }

        $expiresAt = (int) ($unsignedPayload['expires_at'] ?? 0);
        $ts = $now ?? time();
        if ($expiresAt <= $ts) {
            return false;
        }

        return hash_equals($this->signPayload($unsignedPayload), $signature);
    }

    /**
     * Atomically exports a signed manifest array to a `0600` non-executable signed JSON cache file.
     *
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
        $exportData = $unsignedPayload;
        $exportData['signature'] = $signature;

        $jsonBody = (string) json_encode(
            $exportData,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        $fileHmac = hash_hmac('sha256', $jsonBody, $this->signingKey);
        $fileContent = self::FILE_HEADER_PREFIX . $fileHmac . self::FILE_HEADER_SUFFIX . $jsonBody;

        $tmpFile = dirname($safeTarget) . DIRECTORY_SEPARATOR . '.manifest_' . bin2hex(random_bytes(6)) . '.tmp';
        if (!$this->persistAtomically($tmpFile, $safeTarget, $fileContent)) {
            return '';
        }

        return $signature;
    }

    /**
     * Loads and cryptographically verifies a signed manifest from memory without PHP `include` TOCTOU.
     *
     * @return array<string, mixed>|null
     */
    public function loadVerifiedPhpFile(string $targetPath, ?int $now = null): ?array
    {
        $safeTarget = $this->resolveSafeTargetPath($targetPath, false);
        $rawBytes = ($safeTarget !== null && is_file($safeTarget) && is_readable($safeTarget))
            ? file_get_contents($safeTarget)
            : false;
        if (!is_string($rawBytes)) {
            return null;
        }

        return $this->verifyAndDecodeRawManifest($rawBytes, $now);
    }

    /** @return array<string, mixed>|null */
    private function verifyAndDecodeRawManifest(string $rawBytes, ?int $now): ?array
    {
        if (
            preg_match(self::FILE_HEADER_REGEX, $rawBytes, $matches) !== 1
            || !hash_equals(hash_hmac('sha256', $matches[2], $this->signingKey), $matches[1])
        ) {
            return null;
        }

        /** @var mixed $loaded */
        $loaded = json_decode($matches[2], true);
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
        if (
            str_contains($targetPath, "\0")
            || trim($targetPath) === ''
            || preg_match('#(?:^|[\\\\/])\.\.(?:[\\\\/]|$)#', $targetPath) === 1
        ) {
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
        if (
            $realRoot === false
            || $relative === null
            || ($forWrite && !$this->ensureRelativeParentDir($realRoot, $relative))
        ) {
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
        $caseInsensitive = DIRECTORY_SEPARATOR === '\\';

        foreach ($candidates as $prefix) {
            $prefixWithSlash = $prefix . '/';
            $matches = $caseInsensitive
                ? str_starts_with(strtolower($normTarget), strtolower($prefixWithSlash))
                : str_starts_with($normTarget, $prefixWithSlash);
            if ($matches) {
                $rel = substr($normTarget, strlen($prefixWithSlash));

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
            $badSegment = $seg === '' || $seg === '.' || $seg === '..' || str_contains($seg, ':');
            $current .= DIRECTORY_SEPARATOR . $seg;
            $dirFailed = !$badSegment && (
                is_link($current)
                || (!is_dir($current)
                    && (!is_writable(dirname($current)) || (!mkdir($current, 0700) && !is_dir($current))))
            );
            if ($badSegment || $dirFailed) {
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

        $resolved = AppSecretKeyResolver::resolveMasterKey([
            'AMMONLY_MANIFEST_SIGNING_KEY',
            'AMMONLY_APP_KEY',
            'APP_KEY',
            'AMMONLY_APP_SECRET',
        ]);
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
