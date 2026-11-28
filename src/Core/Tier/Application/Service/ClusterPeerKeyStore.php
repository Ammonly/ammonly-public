<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use App\Shared\Infrastructure\Config\InstanceConfigWriter;
use App\Shared\Infrastructure\Filesystem\SafeFilesystemException;
use UnexpectedValueException;

/**
 * File-backed 0600 JSON keystore for per-tier paired signing keys, bearer tokens, and TLS pins in `storage/cluster/`.
 *
 * @package App\Core\Tier\Application\Service
 */
final class ClusterPeerKeyStore implements ResettableCacheInterface
{
    private const string CLUSTER_SUBDIR = '/storage/cluster';
    private const string PEERS_FILE = 'paired_peers.json';
    private const string LEGACY_PEERS_FILE = 'paired_peers.php';
    private const string PEERS_LOCK_FILE = 'paired_peers.lock';

    /** @var array<string, array<string, array<string, mixed>>> In-process cache keyed by storage path. */
    private static array $runtimeCache = [];

    private string $basePath;
    private string $clusterDir;

    public function __construct(?string $basePath = null)
    {
        $resolvedBase = rtrim($basePath ?? dirname(__DIR__, 5), '/\\');
        $this->basePath = $resolvedBase;
        $this->clusterDir = $resolvedBase . self::CLUSTER_SUBDIR;
    }

    public static function resetMemoryState(): void
    {
        self::resetCache();
    }

    public static function resetCache(): void
    {
        self::$runtimeCache = [];
    }

    public function getClusterDirectory(): string
    {
        return $this->clusterDir;
    }

    /**
     * Retrieves stored paired credentials for the given peer tier.
     *
     * @return array<string, mixed>|null
     */
    public function getPeer(AppTier $tier): ?array
    {
        $peers = $this->loadAllPeers();
        $entry = $peers[$tier->value] ?? null;

        return is_array($entry) ? $entry : null;
    }

    /**
     * Resolves dedicated HMAC signing key negotiated during cluster pairing for the target tier.
     */
    public function resolvePairedSigningKey(AppTier $tier): ?string
    {
        $peer = $this->getPeer($tier);
        $key = is_array($peer) ? (string) ($peer['pair_signing_key'] ?? '') : '';

        return $key !== '' ? $key : null;
    }

    /**
     * Resolves dedicated API Bearer token negotiated during cluster pairing for the target tier.
     */
    public function resolvePairedBearerToken(AppTier $tier): ?string
    {
        $peer = $this->getPeer($tier);
        $token = is_array($peer) ? (string) ($peer['cluster_bearer_token'] ?? '') : '';

        return $token !== '' ? $token : null;
    }

    /**
     * Persists or updates paired credentials for a peer tier with 0600 file permissions under exclusive flock.
     *
     * @param array<string, mixed> $peerData
     */
    public function savePeer(AppTier $tier, array $peerData): void
    {
        $this->withExclusiveLock(function () use ($tier, $peerData): void {
            $peers = $this->readPeersFromDisk();
            $peers[$tier->value] = $peerData;
            $this->writePeersAtomically($peers);
        });
    }

    /**
     * Removes paired credentials for a peer tier under exclusive flock.
     */
    public function removePeer(AppTier $tier): void
    {
        $this->withExclusiveLock(function () use ($tier): void {
            $peers = $this->readPeersFromDisk();
            unset($peers[$tier->value]);
            $this->writePeersAtomically($peers);
        });
    }

    /**
     * Persists the host of a paired peer URL into `config/settings/api.php` (`domains.allowed`).
     */
    public function appendTrustedHost(string $url): void
    {
        $host = SafeUriParser::extractHost($url);
        $apiPath = InstanceConfigPaths::apiFile($this->basePath);
        if ($host === null || $host === '' || is_link($apiPath)) {
            return;
        }

        [$systemToken, $allowed] = $this->readApiConfigHostState($apiPath);
        if (in_array($host, $allowed, true)) {
            return;
        }

        $allowed[] = $host;
        try {
            (new InstanceConfigWriter())->writeApiConfig(
                $this->basePath,
                $systemToken,
                null,
                array_values(array_unique($allowed)),
                null
            );
        } catch (SafeFilesystemException $e) {
            error_log('[ClusterPeerKeyStore] Unable to persist trusted peer host: ' . $e->getMessage());
        }
    }

    /** @return array{0: string, 1: list<string>} */
    private function readApiConfigHostState(string $apiPath): array
    {
        if (!is_file($apiPath)) {
            return ['', []];
        }
        /** @var mixed $cfg */
        $cfg = (static fn(string $path): mixed => include $path)($apiPath);
        if (!is_array($cfg)) {
            return ['', []];
        }
        $systemToken = isset($cfg['system_api_token']) && is_string($cfg['system_api_token'])
            ? $cfg['system_api_token']
            : '';
        $domains = is_array($cfg['domains'] ?? null) ? $cfg['domains'] : [];
        $allowed = is_array($domains['allowed'] ?? null)
            ? array_values(array_filter(array_map('strval', $domains['allowed'])))
            : [];

        return [$systemToken, $allowed];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function loadAllPeers(): array
    {
        $path = $this->peersFilePath();
        if (isset(self::$runtimeCache[$path])) {
            return self::$runtimeCache[$path];
        }

        if (is_link($this->clusterDir) || is_link($path)) {
            return [];
        }

        $valid = $this->readPeersFromDisk();
        self::$runtimeCache[$path] = $valid;

        return $valid;
    }

    private function peersFilePath(): string
    {
        return $this->clusterDir . '/' . self::PEERS_FILE;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readPeersFromDisk(): array
    {
        $jsonPath = $this->peersFilePath();
        $loaded = null;
        if (!is_link($this->clusterDir) && !is_link($jsonPath)) {
            if (is_file($jsonPath)) {
                $raw = file_get_contents($jsonPath);
                $loaded = ($raw !== false && json_validate($raw)) ? json_decode($raw, true) : null;
            } else {
                $legacyPath = $this->clusterDir . '/' . self::LEGACY_PEERS_FILE;
                if (is_file($legacyPath) && !is_link($legacyPath)) {
                    $loaded = include $legacyPath;
                }
            }
        }

        return $this->normalizePeersMap($loaded);
    }

    /** @return array<string, array<string, mixed>> */
    private function normalizePeersMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $valid = [];
        foreach ($raw as $key => $entry) {
            if (is_string($key) && is_array($entry)) {
                $valid[$key] = $entry;
            }
        }

        return $valid;
    }

    /** @param callable(): void $callback */
    private function withExclusiveLock(callable $callback): void
    {
        $this->ensureClusterDirectory();
        $lockPath = $this->clusterDir . '/' . self::PEERS_LOCK_FILE;
        if (is_link($lockPath)) {
            throw new UnexpectedValueException('Refusing symlinked cluster peer lock file.');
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
            throw new UnexpectedValueException('Unable to acquire exclusive cluster peer keystore lock.');
        }
        chmod($lockPath, 0600);

        try {
            $callback();
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function ensureClusterDirectory(): void
    {
        if (is_link($this->clusterDir)) {
            throw new UnexpectedValueException('Refusing symlinked cluster directory: ' . $this->clusterDir);
        }
        if (!is_dir($this->clusterDir) && !mkdir($this->clusterDir, 0700, true) && !is_dir($this->clusterDir)) {
            throw new UnexpectedValueException('Failed to create cluster directory: ' . $this->clusterDir);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $peers
     */
    private function writePeersAtomically(array $peers): void
    {
        $this->ensureClusterDirectory();
        $path = $this->peersFilePath();
        if (is_link($path)) {
            throw new UnexpectedValueException('Refusing to write to symlinked cluster peer keystore.');
        }

        $tmpPath = $path . '.tmp.' . bin2hex(random_bytes(8));
        if (is_link($tmpPath)) {
            throw new UnexpectedValueException('Refusing symlinked temporary cluster peer keystore.');
        }

        $json = json_encode($peers, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $this->createAndWriteTempFile($tmpPath, $json);
        clearstatcache(true, $path);
        if (is_link($path) || !rename($tmpPath, $path)) {
            $this->unlinkRegularFile($tmpPath);
            throw new UnexpectedValueException('Failed to atomically commit cluster peer keystore.');
        }
        chmod($path, 0600);
        $this->unlinkRegularFile($this->clusterDir . '/' . self::LEGACY_PEERS_FILE);
        self::$runtimeCache[$path] = $peers;
    }

    private function createAndWriteTempFile(string $tmpPath, string $contents): void
    {
        $prevUmask = umask(0077);
        try {
            $fp = fopen($tmpPath, 'xb');
            if ($fp === false) {
                throw new UnexpectedValueException('Failed to create temporary cluster peer keystore.');
            }
            try {
                chmod($tmpPath, 0600);
                $written = fwrite($fp, $contents);
                if ($written !== strlen($contents) || !fflush($fp)) {
                    throw new UnexpectedValueException('Failed to write cluster peer keystore.');
                }
            } finally {
                fclose($fp);
            }
        } catch (UnexpectedValueException $e) {
            $this->unlinkRegularFile($tmpPath);
            throw $e;
        } finally {
            umask($prevUmask);
        }
    }

    private function unlinkRegularFile(string $path): void
    {
        if (is_file($path) && !is_link($path)) {
            unlink($path);
        }
    }
}
