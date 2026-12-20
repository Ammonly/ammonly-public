<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use JsonException;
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
    private const string TRUSTED_HOSTS_FILE = 'trusted_hosts.json';
    private const string TRUSTED_HOSTS_LOCK_FILE = 'trusted_hosts.lock';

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

    /** @return array<string, mixed>|null */
    public function getPeer(AppTier $tier): ?array
    {
        $entry = $this->loadAllPeers()[$tier->value] ?? null;
        return is_array($entry) ? $entry : null;
    }

    public function resolvePairedSigningKey(AppTier $tier): ?string
    {
        $key = (string) ($this->getPeer($tier)['pair_signing_key'] ?? '');
        return $key !== '' ? $key : null;
    }

    public function resolvePairedBearerToken(AppTier $tier): ?string
    {
        $token = (string) ($this->getPeer($tier)['cluster_bearer_token'] ?? '');
        return $token !== '' ? $token : null;
    }

    /** @param array<string, mixed> $peerData */
    public function savePeer(AppTier $tier, array $peerData): void
    {
        $this->withExclusiveLock(function () use ($tier, $peerData): void {
            $peers = $this->readPeersFromDisk();
            $peers[$tier->value] = $peerData;
            $this->writePeersAtomically($peers);
        });
    }

    public function removePeer(AppTier $tier): void
    {
        $this->withExclusiveLock(function () use ($tier): void {
            $peers = $this->readPeersFromDisk();
            unset($peers[$tier->value]);
            $this->writePeersAtomically($peers);
        });
    }

    /**
     * Persists a paired peer host into non-PHP JSON `storage/cluster/trusted_hosts.json`.
     * Never writes executable PHP into `config/settings/api.php` at runtime.
     */
    public function appendTrustedHost(string $url): void
    {
        $host = SafeUriParser::extractHost($url);
        if ($host === null || $host === '') {
            return;
        }
        $normalizedHost = strtolower(trim($host));
        $hostsPath = $this->trustedHostsFilePath();
        if (is_link($this->clusterDir) || is_link($hostsPath)) {
            error_log('[ClusterPeerKeyStore] Refusing symlinked cluster trusted hosts path.');

            return;
        }

        try {
            $this->withNamedExclusiveLock(self::TRUSTED_HOSTS_LOCK_FILE, function () use ($normalizedHost): void {
                $jsonHosts = $this->readJsonTrustedHosts();
                $apiAllowed = $this->readApiConfigAllowedHosts();
                if (in_array($normalizedHost, $jsonHosts, true) || in_array($normalizedHost, $apiAllowed, true)) {
                    return;
                }
                $jsonHosts[] = $normalizedHost;
                $this->writeJsonTrustedHostsAtomically(array_values(array_unique($jsonHosts)));
            });
        } catch (UnexpectedValueException | JsonException $e) {
            error_log('[ClusterPeerKeyStore] Unable to persist trusted peer host: ' . $e->getMessage());
        }
    }

    /**
     * Loads merged trusted peer hosts from read-only `config/settings/api.php` and `trusted_hosts.json`.
     *
     * @return list<string>
     */
    public function loadTrustedHosts(): array
    {
        $merged = array_merge($this->readApiConfigAllowedHosts(), $this->readJsonTrustedHosts());

        return array_values(array_unique($merged));
    }

    private function trustedHostsFilePath(): string
    {
        return $this->clusterDir . '/' . self::TRUSTED_HOSTS_FILE;
    }

    /** @return list<string> */
    private function readApiConfigAllowedHosts(): array
    {
        $apiPath = InstanceConfigPaths::apiFile($this->basePath);
        if (is_link($apiPath) || !is_file($apiPath)) {
            return [];
        }
        /** @var mixed $cfg */
        $cfg = (static fn(string $path): mixed => include $path)($apiPath);
        $domains = is_array($cfg) && is_array($cfg['domains'] ?? null) ? $cfg['domains'] : [];
        if (!is_array($domains['allowed'] ?? null)) {
            return [];
        }

        return $this->normalizeHostList($domains['allowed']);
    }

    /** @return list<string> */
    private function readJsonTrustedHosts(): array
    {
        $path = $this->trustedHostsFilePath();
        if (is_link($this->clusterDir) || is_link($path) || !is_file($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        if ($raw === false || !json_validate($raw)) {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $this->normalizeHostList($decoded) : [];
    }

    /**
     * @param array<mixed> $raw
     * @return list<string>
     */
    private function normalizeHostList(array $raw): array
    {
        $out = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $out[] = strtolower(trim($entry));
            }
        }

        return array_values(array_unique($out));
    }

    /** @param list<string> $hosts */
    private function writeJsonTrustedHostsAtomically(array $hosts): void
    {
        $this->writeJsonFileAtomically($this->trustedHostsFilePath(), $hosts, 0640, 'trusted hosts file');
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
        $this->withNamedExclusiveLock(self::PEERS_LOCK_FILE, $callback);
    }

    /** @param callable(): void $callback */
    private function withNamedExclusiveLock(string $lockFileName, callable $callback): void
    {
        $this->ensureClusterDirectory();
        $lockPath = $this->clusterDir . '/' . $lockFileName;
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
        if (!is_dir($this->clusterDir) && !mkdir($this->clusterDir, 0750, true) && !is_dir($this->clusterDir)) {
            throw new UnexpectedValueException('Failed to create cluster directory: ' . $this->clusterDir);
        }
        $this->ensureRuntimeGroupReadable($this->clusterDir);
    }

    /** @param array<string, array<string, mixed>> $peers */
    private function writePeersAtomically(array $peers): void
    {
        $path = $this->peersFilePath();
        $this->writeJsonFileAtomically($path, $peers, 0600, 'cluster peer keystore');
        $this->unlinkRegularFile($this->clusterDir . '/' . self::LEGACY_PEERS_FILE);
        self::$runtimeCache[$path] = $peers;
    }

    /** @param array<mixed> $payload */
    private function writeJsonFileAtomically(string $path, array $payload, int $mode, string $label): void
    {
        $this->ensureClusterDirectory();
        if (is_link($path)) {
            throw new UnexpectedValueException('Refusing to write to symlinked ' . $label . '.');
        }
        $tmpPath = $path . '.tmp.' . bin2hex(random_bytes(8));
        if (is_link($tmpPath)) {
            throw new UnexpectedValueException('Refusing symlinked temporary ' . $label . '.');
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $this->createAndWriteTempFile($tmpPath, $json, $mode);
        clearstatcache(true, $path);
        if (is_link($path) || !rename($tmpPath, $path)) {
            $this->unlinkRegularFile($tmpPath);
            throw new UnexpectedValueException('Failed to atomically commit ' . $label . '.');
        }
        chmod($path, $mode);
        if (($mode & 0040) !== 0) {
            $this->ensureRuntimeGroupReadable($path);
        }
    }

    private function ensureRuntimeGroupReadable(string $path): void
    {
        if (DIRECTORY_SEPARATOR !== '/' || is_link($path) || !function_exists('posix_geteuid')
            || posix_geteuid() !== 0 || !function_exists('posix_getgrnam')) {
            return;
        }
        $group = posix_getgrnam('www-data');
        if (!is_array($group)) {
            return;
        }
        $gid = $group['gid'];
        set_error_handler(static fn(): bool => true);
        try {
            chgrp($path, $gid);
        } finally {
            restore_error_handler();
        }
    }

    private function createAndWriteTempFile(string $tmpPath, string $contents, int $mode = 0600): void
    {
        $prevUmask = umask($mode === 0600 ? 0077 : 0027);
        try {
            $fp = fopen($tmpPath, 'xb');
            if ($fp === false) {
                throw new UnexpectedValueException('Failed to create temporary cluster peer keystore.');
            }
            try {
                chmod($tmpPath, $mode);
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
