<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use UnexpectedValueException;

/**
 * Atomic 0600 file and exclusive `flock` persistence helper for local node cluster identity and join state.
 */
final readonly class NodeClusterStateStore
{
    private const string PRIVATE_KEY_FILE = 'node_identity.key';
    private const string PUBLIC_META_FILE = 'node_identity.pub.json';
    private const string LEGACY_PUBLIC_META_FILE = 'node_identity.pub.php';
    private const string JOIN_STATE_FILE = 'join_state.json';
    private const string LEGACY_JOIN_STATE_FILE = 'join_state.php';
    private const string JOIN_LOCK_FILE = 'join_state.lock';

    public function __construct(private string $clusterDir)
    {
    }

    /**
     * @return array{
     *   node_uuid: string, algorithm: string, public_key: string, fingerprint: string, created_at: int
     * }|null
     */
    public function readExistingIdentityMeta(): ?array
    {
        $privPath = $this->clusterDir . '/' . self::PRIVATE_KEY_FILE;
        $pubPath = $this->clusterDir . '/' . self::PUBLIC_META_FILE;
        if (is_link($this->clusterDir) || !is_file($privPath) || is_link($privPath) || is_link($pubPath)) {
            return null;
        }

        $meta = $this->readStructuredFile($pubPath, $this->clusterDir . '/' . self::LEGACY_PUBLIC_META_FILE);
        if ($meta === null || !isset($meta['node_uuid'], $meta['public_key'], $meta['fingerprint'])) {
            return null;
        }

        /**
         * @var array{
         *   node_uuid: string, algorithm: string, public_key: string, fingerprint: string, created_at: int
         * } $meta
         */
        return $meta;
    }

    /**
     * @param array{
     *   node_uuid: string, algorithm: string, public_key: string, fingerprint: string, created_at: int
     * } $meta
     */
    public function persistIdentity(string $privateKey, array $meta): void
    {
        $this->ensureClusterDirectory();
        $this->writeProtectedFile($this->clusterDir . '/' . self::PRIVATE_KEY_FILE, $privateKey . "\n", 0600);
        $this->writeJsonFile($this->clusterDir . '/' . self::PUBLIC_META_FILE, $meta, 0640);
        $this->removeLegacyFile($this->clusterDir . '/' . self::LEGACY_PUBLIC_META_FILE);
    }

    public function readPrivateKey(): string
    {
        $path = $this->clusterDir . '/' . self::PRIVATE_KEY_FILE;
        $raw = !is_link($this->clusterDir) && is_file($path) && !is_link($path) ? file_get_contents($path) : false;
        if ($raw === false || trim($raw) === '') {
            throw new UnexpectedValueException('Node private key is missing or unreadable.');
        }

        return trim($raw);
    }

    /** @return array<string, mixed> */
    public function loadJoinState(): array
    {
        $path = $this->clusterDir . '/' . self::JOIN_STATE_FILE;
        if (is_link($this->clusterDir) || is_link($path)) {
            return [];
        }

        return $this->readStructuredFile($path, $this->clusterDir . '/' . self::LEGACY_JOIN_STATE_FILE) ?? [];
    }

    /** @param array<string, mixed> $state */
    public function saveJoinState(array $state): void
    {
        $this->ensureClusterDirectory();
        $this->writeJsonFile($this->clusterDir . '/' . self::JOIN_STATE_FILE, $state, 0600);
        $this->removeLegacyFile($this->clusterDir . '/' . self::LEGACY_JOIN_STATE_FILE);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withExclusiveJoinLock(callable $callback): mixed
    {
        $this->ensureClusterDirectory();
        $lockPath = $this->clusterDir . '/' . self::JOIN_LOCK_FILE;
        if (is_link($lockPath)) {
            throw new UnexpectedValueException('Refusing symlinked cluster join lock file.');
        }
        $prevUmask = umask(0077);
        try {
            $fp = fopen($lockPath, 'cb+');
        } finally {
            umask($prevUmask);
        }
        if ($fp === false || !flock($fp, LOCK_EX)) {
            if (is_resource($fp)) {
                fclose($fp);
            }
            throw new UnexpectedValueException('Unable to acquire cluster join token lock.');
        }
        chmod($lockPath, 0600);

        try {
            return $callback();
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function ensureClusterDirectory(): void
    {
        if (is_link($this->clusterDir)) {
            throw new UnexpectedValueException('Refusing symlinked storage/cluster directory.');
        }
        if (!is_dir($this->clusterDir) && !mkdir($this->clusterDir, 0700, true) && !is_dir($this->clusterDir)) {
            throw new UnexpectedValueException('Failed to create storage/cluster directory.');
        }
    }

    private function writeProtectedFile(string $path, string $contents, int $mode): void
    {
        if (is_link($path)) {
            throw new UnexpectedValueException('Refusing to write to symlinked cluster file: ' . basename($path));
        }

        $tmp = $path . '.tmp.' . bin2hex(random_bytes(8));
        if (is_link($tmp)) {
            throw new UnexpectedValueException('Refusing symlinked temporary cluster file.');
        }

        $this->createAndWriteTempFile($tmp, $contents, $mode, basename($path));
        clearstatcache(true, $path);
        if (is_link($path) || !rename($tmp, $path)) {
            $this->unlinkRegularFile($tmp);
            throw new UnexpectedValueException('Failed to commit protected cluster file: ' . basename($path));
        }
        chmod($path, $mode);
    }

    private function createAndWriteTempFile(string $tmp, string $contents, int $mode, string $label): void
    {
        $prevUmask = umask(0077);
        try {
            $fp = fopen($tmp, 'xb');
            if ($fp === false) {
                throw new UnexpectedValueException('Failed to create protected cluster file: ' . $label);
            }
            try {
                chmod($tmp, $mode);
                $written = fwrite($fp, $contents);
                if ($written !== strlen($contents) || !fflush($fp)) {
                    throw new UnexpectedValueException('Failed to write protected cluster file: ' . $label);
                }
            } finally {
                fclose($fp);
            }
        } catch (UnexpectedValueException $e) {
            $this->unlinkRegularFile($tmp);
            throw $e;
        } finally {
            umask($prevUmask);
        }
    }

    /** @param array<string, mixed> $data */
    private function writeJsonFile(string $path, array $data, int $mode): void
    {
        $encoded = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $this->writeProtectedFile($path, $encoded, $mode);
    }

    /** @return array<string, mixed>|null */
    private function readStructuredFile(string $jsonPath, string $legacyPhpPath): ?array
    {
        $loaded = null;
        if (is_file($jsonPath)) {
            $raw = file_get_contents($jsonPath);
            $loaded = ($raw !== false && json_validate($raw)) ? json_decode($raw, true) : null;
        } elseif (is_file($legacyPhpPath) && !is_link($legacyPhpPath)) {
            $loaded = include $legacyPhpPath;
        }

        return is_array($loaded) ? $loaded : null;
    }

    private function removeLegacyFile(string $legacyPath): void
    {
        $this->unlinkRegularFile($legacyPath);
    }

    private function unlinkRegularFile(string $path): void
    {
        if (is_file($path) && !is_link($path)) {
            unlink($path);
        }
    }
}
