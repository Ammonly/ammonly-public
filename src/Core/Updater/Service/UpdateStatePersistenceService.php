<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asset\YiiAssetManager;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Translation\Infrastructure\Source\TranslationSourceStamp;
use App\Core\Updater\{
    Domain\Repository\SystemVersionRepositoryInterface, Dto\UpdateManifestDto, Exception\UpdaterException,
    Infrastructure\Repository\SqlSystemPatchRepository, Infrastructure\Repository\SqlSystemVersionRepository,
};
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Exception;
use FilesystemIterator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Yiisoft\Files\FileHelper;
use ZipArchive;

/**
 * Manages tier-isolated package staging, manifest inspection, single-source DB version state, and cache purging.
 *
 * @phpstan-type StagedToken array{
 *     token:string, dir:string, zip:string, filename:string, size_bytes:int,
 *     tier:string, expires_at:int, source_type:string, source_reference:?string, package_kind:string
 * }
 */
final class UpdateStatePersistenceService
{
    public const int DEFAULT_STAGING_TTL_SECONDS = 900;
    public const string KIND_RELEASE = 'release';
    public const string KIND_HOTFIX = 'hotfix';
    private const string STAGED_TOKEN_PREFIX = 'staged_tok_';
    private const string TOKEN_REGEX = '/\A[a-f0-9]{32}\z/';
    private const string REL_UPDATES_DIR = '/storage/updates';
    private const string REL_PACKAGE_ZIP = '/package.zip';
    private const string REL_META_JSON = '/meta.json';
    private const string JSON_EXT = '.json';
    private const string INSTALLED_MANIFEST_PREFIX = '/installed_manifest_';

    private readonly AppTier $activeTier;
    public function __construct(
        private readonly string $projectRoot, private readonly ?PDO $pdo = null,
        private readonly ?SystemVersionRepositoryInterface $versionRepository = null, ?AppTier $tier = null,
    ) {
        $this->activeTier = $tier ?? self::detectInstalledTier($projectRoot);
    }
    public function getActiveTier(): AppTier { return $this->activeTier; }
    public static function detectInstalledTier(string $projectRoot): AppTier
    {
        $file = InstanceConfigPaths::installedFile($projectRoot);
        $loaded = (is_file($file) && is_readable($file)) ? (static fn(string $p): mixed => include $p)($file) : null;
        $prof = is_array($loaded) && is_string($loaded['profile'] ?? null) ? trim($loaded['profile']) : '';
        return ($prof !== '' ? AppTier::tryFromProfile($prof) : null) ?? (new TierPrefixResolver())->resolveTier();
    }

    /** @return array{dir: string, zip: string, sig: ?string} */
    public function createImmutableStagingSnapshot(string $zipPackagePath, ?string $signaturePath = null): array
    {
        if (is_link($zipPackagePath) || !is_file($zipPackagePath) || !is_readable($zipPackagePath)) {
            throw new UpdaterException(sprintf('Update archive not found or unreadable at: %s', $zipPackagePath));
        }
        if ($signaturePath !== null && (is_link($signaturePath) || !is_file($signaturePath))) {
            throw new UpdaterException(sprintf('Specified signature file not found: %s', $signaturePath));
        }
        $privateDir = $this->projectRoot . self::REL_UPDATES_DIR . '/private_pkg_' . bin2hex(random_bytes(8));
        FileHelper::ensureDirectory($privateDir, 0700);
        @chmod($privateDir, 0700);
        $immutableZip = $privateDir . self::REL_PACKAGE_ZIP;
        if (!@copy($zipPackagePath, $immutableZip)) {
            FileHelper::removeDirectory($privateDir);
            throw new UpdaterException(sprintf('Failed to stage immutable update package copy: %s', $zipPackagePath));
        }
        @chmod($immutableZip, 0600);
        $candSig = $signaturePath ?? ($zipPackagePath . '.sig');
        $immutableSig = null;
        if (!is_link($candSig) && is_file($candSig) && is_readable($candSig)) {
            $immutableSig = $privateDir . '/package.zip.sig';
            if (!@copy($candSig, $immutableSig)) {
                FileHelper::removeDirectory($privateDir);
                throw new UpdaterException('Failed to stage immutable package envelope signature copy.');
            }
            @chmod($immutableSig, 0600);
        }
        return ['dir' => $privateDir, 'zip' => $immutableZip, 'sig' => $immutableSig];
    }

    /** @return StagedToken */
    public function stageUploadedZipForInspection(
        string $zipPath, string $clientFilename, int $actorId,
        int $ttlSeconds = self::DEFAULT_STAGING_TTL_SECONDS,
        string $sourceType = 'manual_zip', ?string $sourceReference = null,
        string $packageKind = self::KIND_RELEASE,
    ): array {
        $this->pruneExpiredStagedTokens();
        if ($actorId <= 0 || is_link($zipPath) || !is_file($zipPath) || !is_readable($zipPath)) {
            throw new UpdaterException('Uploaded update archive is unreadable or actor context is invalid.');
        }
        $normKind = strtolower(trim($packageKind)) === self::KIND_HOTFIX ? self::KIND_HOTFIX : self::KIND_RELEASE;
        $token = bin2hex(random_bytes(16));
        $dir = $this->resolveTokenDirectory($token);
        FileHelper::ensureDirectory($dir, 0700);
        @chmod($dir, 0700);
        $zipTarget = $dir . self::REL_PACKAGE_ZIP;
        if (!@copy($zipPath, $zipTarget)) {
            FileHelper::removeDirectory($dir);
            throw new UpdaterException('Failed to copy uploaded update package into private staging area.');
        }
        @chmod($zipTarget, 0600);
        $cleanName = $this->sanitizeClientFilename($clientFilename);
        $sizeBytes = max(0, (int) (@filesize($zipTarget) ?: 0));
        $expiresAt = time() + max(60, $ttlSeconds);
        $safeRef = ($sourceReference !== null && trim($sourceReference) !== '')
            ? substr(trim($sourceReference), 0, 500) : $cleanName;
        $meta = [
            'token' => $token, 'actor_id' => $actorId, 'target_tier' => $this->activeTier->value,
            'filename' => $cleanName, 'size_bytes' => $sizeBytes, 'created_at' => time(),
            'expires_at' => $expiresAt, 'source_type' => $sourceType, 'source_reference' => $safeRef,
            'package_kind' => $normKind,
        ];
        file_put_contents($dir . self::REL_META_JSON, (string) json_encode($meta, JSON_PRETTY_PRINT));
        @chmod($dir . self::REL_META_JSON, 0600);

        return [
            'token' => $token, 'dir' => $dir, 'zip' => $zipTarget, 'filename' => $cleanName,
            'size_bytes' => $sizeBytes, 'tier' => $this->activeTier->value, 'expires_at' => $expiresAt,
            'source_type' => $sourceType, 'source_reference' => $safeRef, 'package_kind' => $normKind,
        ];
    }

    /** @return StagedToken */
    public function resolveStagedToken(string $token, int $actorId, ?string $expectedPackageKind = null): array
    {
        $this->pruneExpiredStagedTokens();
        $cleanToken = strtolower(trim($token));
        if ($actorId <= 0 || preg_match(self::TOKEN_REGEX, $cleanToken) !== 1) {
            throw new UpdaterException('Invalid or malformed staged update token.');
        }
        $dir = $this->resolveTokenDirectory($cleanToken);
        $metaFile = $dir . self::REL_META_JSON;
        $zipFile = $dir . self::REL_PACKAGE_ZIP;
        if (is_link($dir) || !is_file($metaFile) || !is_file($zipFile)) {
            throw new UpdaterException('Staged update package was not found or has already expired.');
        }
        $rawMeta = (string) @file_get_contents($metaFile);
        $meta = json_validate($rawMeta) ? json_decode($rawMeta, true) : null;
        if (!is_array($meta) || (int) ($meta['actor_id'] ?? 0) !== $actorId) {
            throw new UpdaterException('Access denied: staged update package belongs to another administrator.');
        }
        $this->assertStagedTokenScope($meta, $dir, $expectedPackageKind);
        $filename = (string) ($meta['filename'] ?? 'update-package.zip');
        $tokenKind = strtolower(trim((string) ($meta['package_kind'] ?? self::KIND_RELEASE)));

        return [
            'token' => $cleanToken, 'dir' => $dir, 'zip' => $zipFile, 'filename' => $filename,
            'size_bytes' => (int) ($meta['size_bytes'] ?? 0), 'tier' => $this->activeTier->value,
            'expires_at' => (int) ($meta['expires_at'] ?? 0),
            'source_type' => (string) ($meta['source_type'] ?? 'manual_zip'),
            'source_reference' => isset($meta['source_reference']) ? (string) $meta['source_reference'] : $filename,
            'package_kind' => $tokenKind,
        ];
    }

    /** @param array<string, mixed> $meta */
    private function assertStagedTokenScope(array $meta, string $dir, ?string $expectedPackageKind): void
    {
        $tokenTier = strtolower(trim((string) ($meta['target_tier'] ?? '')));
        if ($tokenTier !== '' && $tokenTier !== $this->activeTier->value) {
            throw new UpdaterException(
                sprintf('Staged package tier mismatch: "%s" vs "%s".', $tokenTier, $this->activeTier->value)
            );
        }
        $tokenKind = strtolower(trim((string) ($meta['package_kind'] ?? self::KIND_RELEASE)));
        if ($expectedPackageKind !== null && $tokenKind !== strtolower(trim($expectedPackageKind))) {
            throw new UpdaterException(sprintf(
                'Staged package kind mismatch: cannot apply "%s" token through "%s" pipeline.',
                $tokenKind,
                strtolower(trim($expectedPackageKind))
            ));
        }
        if ((int) ($meta['expires_at'] ?? 0) < time()) {
            FileHelper::removeDirectory($dir);
            throw new UpdaterException('Staged update package has expired. Please upload the ZIP archive again.');
        }
    }

    public function discardStagedToken(string $token, int $actorId): bool
    {
        $resolved = $this->resolveStagedToken($token, $actorId);
        FileHelper::removeDirectory($resolved['dir']);

        return true;
    }

    public function cleanStagingForToken(string $dir): void
    {
        if (!is_link($dir) && is_dir($dir)) {
            FileHelper::removeDirectory($dir);
        }
    }

    public function pruneExpiredStagedTokens(?int $nowTimestamp = null): int
    {
        $updatesDir = $this->projectRoot . self::REL_UPDATES_DIR;
        if (is_link($updatesDir) || !is_dir($updatesDir)) {
            return 0;
        }
        $now = $nowTimestamp ?? time();
        $pruned = 0;
        foreach (new FilesystemIterator($updatesDir, FilesystemIterator::SKIP_DOTS) as $item) {
            if ($this->isExpiredStagedEntry($item, $now)) {
                FileHelper::removeDirectory($item->getPathname());
                $pruned++;
            }
        }
        return $pruned;
    }

    private function isExpiredStagedEntry(\SplFileInfo $item, int $now): bool
    {
        if (!$item->isDir() || $item->isLink() || !str_starts_with($item->getFilename(), self::STAGED_TOKEN_PREFIX)) {
            return false;
        }
        $metaFile = $item->getPathname() . self::REL_META_JSON;
        $raw = is_file($metaFile) ? (string) @file_get_contents($metaFile) : '';
        $meta = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;
        $expiresAt = is_array($meta) ? (int) ($meta['expires_at'] ?? 0) : 0;
        return $expiresAt <= 0 || $expiresAt < $now;
    }

    public function readManifestFromZip(string $zipPath): UpdateManifestDto
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new UpdaterException(sprintf('Failed to read manifest from ZIP: %s', $zipPath));
        }
        $raw = $zip->getFromName('manifest' . self::JSON_EXT);
        $manifestContent = $raw !== false ? $raw : $zip->getFromName('ammonly/manifest' . self::JSON_EXT);
        $zip->close();
        if ($manifestContent === false || trim($manifestContent) === '') {
            throw new UpdaterException('Archive does not contain a valid manifest.json.');
        }
        /** @var array<string, mixed>|null $data */
        $data = json_decode($manifestContent, true);
        if (!is_array($data)) {
            throw new UpdaterException('Manifest JSON syntax error in archive.');
        }

        return UpdateManifestDto::fromArray($data);
    }

    public function resolveCurrentVersion(): ?string
    {
        return $this->resolveVersionRepository()?->findCurrentVersion();
    }
    public function resolveCurrentEpoch(): int { return $this->resolveVersionRepository()?->getCurrentEpoch() ?? 1; }
    private function resolveVersionRepository(): ?SystemVersionRepositoryInterface
    {
        return $this->versionRepository
            ?? ($this->pdo !== null ? new SqlSystemVersionRepository($this->pdo, $this->activeTier->prefix()) : null);
    }
    private function resolveTokenDirectory(string $token): string
    {
        return $this->projectRoot . self::REL_UPDATES_DIR . '/' . self::STAGED_TOKEN_PREFIX . $token;
    }
    public function loadInstalledManifest(): ?UpdateManifestDto
    {
        $updatesDir = $this->projectRoot . self::REL_UPDATES_DIR;
        $tierManifest = $updatesDir . self::INSTALLED_MANIFEST_PREFIX . $this->activeTier->value . self::JSON_EXT;
        $manifestFile = is_file($tierManifest) ? $tierManifest : ($updatesDir . '/installed_manifest' . self::JSON_EXT);
        if (!is_file($manifestFile) || !is_readable($manifestFile)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($manifestFile), true);
        return is_array($data) ? UpdateManifestDto::fromArray($data) : null;
    }
    /** @param array<string, mixed> $metadata */
    public function persistVersionState(
        string $version, int $epoch, ?string $packageChecksum = null, ?string $stagingDir = null, array $metadata = [],
    ): int {
        $stateDir = $this->projectRoot . self::REL_UPDATES_DIR;
        FileHelper::ensureDirectory($stateDir);
        $isAllTiers = $this->copyStagedManifestsAndDetectGlobalScope($stagingDir, $stateDir);
        $repo = $this->resolveVersionRepository();
        if ($repo === null) {
            return 0;
        }
        $entry = array_merge($metadata, [
            'version' => $version, 'epoch' => max(1, $epoch), 'profile' => $this->activeTier->value,
            'package_checksum' => $packageChecksum ?? ($metadata['package_checksum'] ?? null),
            'status' => (string) ($metadata['status'] ?? 'installed'),
        ]);
        $mirrors = $isAllTiers && ($entry['status'] === 'installed') ? $this->resolveInstalledSiblingPrefixes() : [];
        return $repo instanceof SqlSystemVersionRepository
            ? $repo->recordEntry($entry, $mirrors)
            : $repo->recordEntry($entry);
    }
    private function copyStagedManifestsAndDetectGlobalScope(?string $stagingDir, string $stateDir): bool
    {
        if (($src = $this->resolveStagedManifestSource($stagingDir)) === null) {
            return false;
        }
        @copy($src, $stateDir . self::INSTALLED_MANIFEST_PREFIX . $this->activeTier->value . self::JSON_EXT);
        @copy($src, $stateDir . '/installed_manifest' . self::JSON_EXT);
        $raw = (string) @file_get_contents($src);
        $parsed = json_validate($raw) ? json_decode($raw, true) : null;
        $mTier = is_array($parsed) ? strtolower(trim((string) ($parsed['target_tier'] ?? ''))) : 'single';
        if ($mTier !== '' && $mTier !== 'all') {
            return false;
        }
        foreach (AppTier::cases() as $peer) {
            @copy($src, $stateDir . self::INSTALLED_MANIFEST_PREFIX . $peer->value . self::JSON_EXT);
        }
        return true;
    }
    private function resolveStagedManifestSource(?string $stagingDir): ?string
    {
        if ($stagingDir === null) {
            return null;
        }
        foreach (['/manifest', '/ammonly/manifest'] as $rel) {
            if (is_file($path = $stagingDir . $rel . self::JSON_EXT)) {
                return $path;
            }
        }
        return null;
    }
    /** @return list<string> */
    private function resolveInstalledSiblingPrefixes(): array
    {
        $all = SystemVersionBaselineRepairService::resolveCoHostedTierPrefixes($this->pdo, $this->projectRoot);
        $activePfx = $this->activeTier->prefix();

        return array_values(array_filter($all, static fn(string $p): bool => $p !== $activePfx));
    }

    public function purgeCache(): void
    {
        SqlSystemVersionRepository::resetMemoryState();
        SqlSystemPatchRepository::resetMemoryState();
        SqlTableSchemaHelper::resetCache();
        TranslationSourceStamp::invalidate();
        YiiAssetManager::resetMemoryState();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        $resetTs = (string) (int) round(microtime(true) * 1_000_000);
        foreach (['/storage/runtime', '/runtime'] as $relRuntime) {
            $runtimeDir = $this->projectRoot . $relRuntime;
            if (is_dir($runtimeDir) && !is_link($runtimeDir) && is_writable($runtimeDir)) {
                @file_put_contents($runtimeDir . '/.opcache_reset', $resetTs);
            }
        }
        foreach (['/storage/cache', '/storage/runtime/cache', '/runtime/cache'] as $rel) {
            $this->purgeCacheDirectory($this->projectRoot . $rel);
        }
    }

    private function sanitizeClientFilename(string $rawFilename): string
    {
        $sanitized = (string) preg_replace('/[^\w.-]/', '_', basename(str_replace('\\', '/', trim($rawFilename))));

        return $sanitized !== '' && str_ends_with(strtolower($sanitized), '.zip')
            ? substr($sanitized, 0, 200)
            : 'update-package.zip';
    }

    private function purgeCacheDirectory(string $cacheDir): void
    {
        if (is_link($cacheDir) || !is_dir($cacheDir)) {
            return;
        }
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $item) {
                if (!$item->isLink() && $item->isDir()) {
                    @rmdir($item->getPathname());
                } elseif (!$item->isLink() && $item->isFile() && $item->getFilename() !== '.gitkeep') {
                    FileHelper::unlink($item->getPathname());
                }
            }
        } catch (Exception $e) {
            error_log('[UpdateStatePersistenceService] Cache directory purge notice: ' . $e->getMessage());
        }
    }
}
