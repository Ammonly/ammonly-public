<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use FilesystemIterator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;
use App\Core\Updater\Infrastructure\Repository\{SqlSystemPatchRepository, SqlSystemVersionRepository};
use App\Core\Asset\YiiAssetManager;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Translation\Infrastructure\Source\TranslationSourceStamp;
use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\KeyRing\TufKeyringPersistenceHelper;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Yiisoft\Files\FileHelper;

/**
 * Manages tier-isolated package staging, manifest inspection, single-source DB version state, and cache purging.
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
    ) { $this->activeTier = $tier ?? self::detectInstalledTier($projectRoot); }
    public function getActiveTier(): AppTier { return $this->activeTier; }
    /** @return list<string> */
    public function resolveActiveHotfixIds(): array
    {
        return LocalCoreModificationGuard::resolveActiveHotfixIds($this->pdo, $this->activeTier);
    }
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
        $immutableZip = $privateDir . self::REL_PACKAGE_ZIP;
        $this->copyFileToPrivateStaging($zipPackagePath, $privateDir, $immutableZip);
        $candSig = $signaturePath ?? ($zipPackagePath . '.sig');
        $immutableSig = null;
        if (!is_link($candSig) && is_file($candSig) && is_readable($candSig)) {
            $immutableSig = $privateDir . '/package.zip.sig';
            $this->copyFileToPrivateStaging($candSig, $privateDir, $immutableSig);
        }
        return ['dir' => $privateDir, 'zip' => $immutableZip, 'sig' => $immutableSig];
    }

    private function copyFileToPrivateStaging(string $src, string $dir, string $dest): void
    {
        FileHelper::ensureDirectory($dir, 0700);
        @chmod($dir, 0700);
        if (!@copy($src, $dest)) {
            FileHelper::removeDirectory($dir);
            throw new UpdaterException(sprintf('Failed to stage immutable update package copy: %s', $src));
        }
        @chmod($dest, 0600);
    }

    /** @return StagedToken */
    public function stageUploadedZipForInspection(
        string $zipPath, string $clientFilename, int $actorId, int $ttlSeconds = self::DEFAULT_STAGING_TTL_SECONDS,
        string $sourceType = 'manual_zip', ?string $sourceReference = null, string $packageKind = self::KIND_RELEASE,
    ): array {
        $this->pruneExpiredStagedTokens();
        if ($actorId <= 0 || is_link($zipPath) || !is_file($zipPath) || !is_readable($zipPath)) {
            throw new UpdaterException('Uploaded update archive is unreadable or actor context is invalid.');
        }
        $normKind = strtolower(trim($packageKind)) === self::KIND_HOTFIX ? self::KIND_HOTFIX : self::KIND_RELEASE;
        $token = bin2hex(random_bytes(16));
        $dir = $this->resolveTokenDirectory($token);
        $this->copyFileToPrivateStaging($zipPath, $dir, $zipTarget = $dir . self::REL_PACKAGE_ZIP);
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
            $exp = strtolower(trim($expectedPackageKind));
            $msg = sprintf('Staged package kind mismatch: cannot apply "%s" token through "%s".', $tokenKind, $exp);
            throw new UpdaterException($msg);
        }
        if ((int) ($meta['expires_at'] ?? 0) < time()) {
            FileHelper::removeDirectory($dir);
            throw new UpdaterException('Staged update package has expired. Please upload the ZIP archive again.');
        }
    }

    public function discardStagedToken(string $token, int $actorId): bool
    {
        FileHelper::removeDirectory($this->resolveStagedToken($token, $actorId)['dir']);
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
        if (is_link($updatesDir = $this->projectRoot . self::REL_UPDATES_DIR) || !is_dir($updatesDir)) {
            return 0;
        }
        [$now, $pruned] = [$nowTimestamp ?? time(), 0];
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
        $raw = is_file($m = $item->getPathname() . self::REL_META_JSON) ? (string) @file_get_contents($m) : '';
        $meta = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;
        return ($exp = is_array($meta) ? (int) ($meta['expires_at'] ?? 0) : 0) <= 0 || $exp < $now;
    }
    public function readManifestFromZip(string $zipPath): UpdateManifestDto
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new UpdaterException(sprintf('Failed to read manifest from ZIP: %s', $zipPath));
        }
        $raw = $zip->getFromName('manifest' . self::JSON_EXT);
        $content = $raw !== false ? $raw : $zip->getFromName('ammonly/manifest' . self::JSON_EXT);
        $zip->close();
        if ($content === false || trim($content) === '') {
            throw new UpdaterException('Archive does not contain a valid manifest.json.');
        }
        if (!is_array($data = json_decode($content, true))) {
            throw new UpdaterException('Manifest JSON syntax error in archive.');
        }
        return UpdateManifestDto::fromArray($data);
    }
    public function resolveCurrentVersion(): ?string
    {
        $dbVer = $this->resolveVersionRepository()?->findCurrentVersion();
        if ($dbVer !== null && trim($dbVer) !== '') {
            return $dbVer;
        }
        $fallback = $this->loadInstalledManifest() ?? $this->loadRootManifest();
        return $fallback !== null ? $fallback->version : null;
    }
    public function resolveCurrentEpoch(): int
    {
        $repo = $this->resolveVersionRepository();
        if ($repo !== null && $repo->findCurrentVersion() !== null) {
            return max(1, $repo->getCurrentEpoch());
        }
        $fallback = $this->loadInstalledManifest() ?? $this->loadRootManifest();
        return max(1, $fallback !== null ? $fallback->epoch : 1);
    }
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
        return (is_file($tierManifest) && !is_link($tierManifest) && is_readable($tierManifest))
            ? $this->decodeReleaseManifestFile($tierManifest, false)
            : $this->decodeReleaseManifestFile($updatesDir . '/installed_manifest' . self::JSON_EXT, true);
    }
    private function loadRootManifest(): ?UpdateManifestDto
    {
        return $this->decodeReleaseManifestFile($this->projectRoot . '/manifest' . self::JSON_EXT, true);
    }
    private function decodeReleaseManifestFile(string $path, bool $enforceTierScope): ?UpdateManifestDto
    {
        $raw = (!is_link($path) && is_file($path) && is_readable($path)) ? (string) @file_get_contents($path) : '';
        $dto = ($raw !== '' && json_validate($raw) && is_array($d = json_decode($raw, true)))
            ? UpdateManifestDto::fromArray($d) : null;
        if ($dto === null || $dto->isHotfix() || !$dto->hasExplicitVersion || trim($dto->version) === '') {
            return null;
        }
        $mTier = strtolower(trim((string) ($dto->targetTier ?? '')));
        return (!$enforceTierScope || $mTier === '' || $mTier === 'all' || $mTier === $this->activeTier->value)
            ? $dto : null;
    }

    /** @param array<string, mixed> $metadata */
    public function persistVersionState(
        string $version, int $epoch, ?string $packageChecksum = null, ?string $stagingDir = null, array $metadata = [],
    ): int {
        $stateDir = $this->projectRoot . self::REL_UPDATES_DIR;
        FileHelper::ensureDirectory($stateDir);
        TufKeyringPersistenceHelper::ensureTrustedKeyringInitialized($this->projectRoot);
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
        return array_values(array_filter($all, fn(string $p): bool => $p !== $this->activeTier->prefix()));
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
            if (is_dir($r = $this->projectRoot . $relRuntime) && !is_link($r) && is_writable($r)) {
                @file_put_contents($r . '/.opcache_reset', $resetTs);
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
            ? substr($sanitized, 0, 200) : 'update-package.zip';
    }

    private function purgeCacheDirectory(string $cacheDir): void
    {
        if (is_link($cacheDir) || !is_dir($cacheDir)) {
            return;
        }
        try {
            $dirIt = new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($dirIt, RecursiveIteratorIterator::CHILD_FIRST) as $item) {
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
