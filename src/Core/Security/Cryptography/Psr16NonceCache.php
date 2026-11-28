<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Filesystem\SafeFilesystemException;
use Exception;
use Psr\SimpleCache\CacheInterface;

/**
 * Persistent PSR-16 implementation of NonceCacheInterface for cross-request replay protection.
 *
 * @package App\Core\Security\Cryptography
 */
final readonly class Psr16NonceCache implements NonceCacheInterface
{
    private const string CACHE_KEY_PREFIX = 'api_nonce_';

    public function __construct(
        private CacheInterface $cache,
        private ?string $lockDirectory = null
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function recordNonce(string $nonce, int $ttlSeconds): bool
    {
        $clean = trim($nonce);
        $lockFile = $clean !== '' ? $this->prepareSafeLockFilePath() : null;
        $lockHandle = $lockFile !== null ? $this->openLockHandle($lockFile) : false;
        if (!is_resource($lockHandle)) {
            return false;
        }

        $key = self::CACHE_KEY_PREFIX . hash('sha256', $clean);
        $stored = false;
        $locked = false;
        try {
            $locked = flock($lockHandle, LOCK_EX);
            if ($locked && !$this->cache->has($key)) {
                $stored = $this->cache->set($key, time(), max(1, $ttlSeconds));
            }
        } catch (Exception $e) {
            error_log('[Psr16NonceCache] cache error: ' . $e->getMessage());
        } finally {
            if ($locked) {
                flock($lockHandle, LOCK_UN);
            }
            fclose($lockHandle);
        }

        return $stored;
    }

    private function prepareSafeLockFilePath(): ?string
    {
        $lockDir = $this->resolvePrivateLockDirectory();
        if (is_link($lockDir)) {
            return null;
        }

        try {
            SafeDirectory::ensure($lockDir, 0700);
        } catch (SafeFilesystemException $e) {
            error_log('[Psr16NonceCache] Lock directory unavailable: ' . $e->getMessage());
            return null;
        }

        return SafeStoragePathResolver::resolveWritable($lockDir, 'ammonly_nonce.lock');
    }

    /**
     * @return resource|false
     */
    private function openLockHandle(string $lockFile): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return fopen($lockFile, 'cb');
        } finally {
            restore_error_handler();
        }
    }

    private function resolvePrivateLockDirectory(): string
    {
        if ($this->lockDirectory !== null && trim($this->lockDirectory) !== '') {
            return $this->lockDirectory;
        }

        return InstanceConfigPaths::rootDir() . '/storage/cache/locks';
    }

    /**
     * {@inheritdoc}
     */
    public function prune(): void
    {
        // Expiration is managed natively by the underlying PSR-16 SimpleCache TTL.
    }
}
