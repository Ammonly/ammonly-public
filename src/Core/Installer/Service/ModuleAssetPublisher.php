<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Installer\InstallerException;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use InvalidArgumentException;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Publishes frontend module and extension assets from Resources/assets into public/assets/.
 */
final readonly class ModuleAssetPublisher
{
    private const string MODULE_NAME_PATTERN = '/^[\w-]+$/';
    private const string BLOCKED_ASSET_PATTERN = '/\.(?:php[0-9s]?|phtml|phar|pht)(?:\.|$)/i';

    public function __construct(
        private string $publicAssetsBasePath,
    ) {
    }

    /**
     * Publishes assets for a given module path and target module name.
     */
    public function publish(string $moduleSourceDir, string $moduleName, bool $pruneOrphaned = true): int
    {
        $this->assertValidModuleName($moduleName);
        if (is_link($moduleSourceDir) || is_link($this->publicAssetsBasePath)) {
            throw new InstallerException('Refusing to publish module assets across symlinked root directories.');
        }

        $realSourceDir = $this->resolveValidatedSourceDir($moduleSourceDir);
        $realModulesRoot = $realSourceDir !== null ? $this->ensureSafeModulesRoot() : null;
        if ($realSourceDir === null || $realModulesRoot === null) {
            return 0;
        }

        $targetDir = $realModulesRoot . DIRECTORY_SEPARATOR . $moduleName;
        if (is_link($targetDir)) {
            throw new InstallerException("Refusing to publish assets into symlink target '{$moduleName}'.");
        }

        $publishedCount = $this->copyDirectory($realSourceDir, $targetDir, $realSourceDir, $realModulesRoot);
        if ($pruneOrphaned) {
            $this->pruneOrphanedFiles($realSourceDir, $targetDir);
        }

        return $publishedCount;
    }

    private function resolveValidatedSourceDir(string $moduleSourceDir): ?string
    {
        $realModuleDir = realpath($moduleSourceDir);
        if ($realModuleDir === false || !is_dir($realModuleDir)) {
            return null;
        }
        $assetsSourceDir = $realModuleDir . DIRECTORY_SEPARATOR . 'Resources' . DIRECTORY_SEPARATOR . 'assets';
        if (is_link($assetsSourceDir) || !is_dir($assetsSourceDir)) {
            return null;
        }
        $realSourceDir = realpath($assetsSourceDir);

        return ($realSourceDir !== false && $this->isPathInside($realSourceDir, $realModuleDir))
            ? $realSourceDir
            : null;
    }

    /** @return array{files: list<string>, folders: list<string>} */
    public function findDeletedFiles(string $sourceDir, string $targetDir): array
    {
        if (is_link($sourceDir) || is_link($targetDir) || !is_dir($sourceDir) || !is_dir($targetDir)) {
            return ['files' => [], 'folders' => []];
        }
        $realSource = realpath($sourceDir);
        $realTarget = realpath($targetDir);
        if ($realSource === false || $realTarget === false) {
            return ['files' => [], 'folders' => []];
        }
        [$files, $folders] = [[], []];
        $this->collectOrphanedEntries($realSource, $realTarget, '', $files, $folders);

        return ['files' => $files, 'folders' => $folders];
    }

    public function pruneOrphanedFiles(string $sourceDir, string $targetDir): int
    {
        $realTargetRoot = (!is_link($targetDir) && is_dir($targetDir)) ? realpath($targetDir) : false;
        if ($realTargetRoot === false) {
            return 0;
        }
        $deleted = $this->findDeletedFiles($sourceDir, $realTargetRoot);
        $removedFiles = 0;
        foreach ($deleted['files'] as $relFile) {
            if ($this->unlinkSafeTargetFile($realTargetRoot, $relFile)) {
                $removedFiles++;
            }
        }
        foreach ($deleted['folders'] as $relFolder) {
            $this->rmdirSafeTargetFolder($realTargetRoot, $relFolder);
        }

        return $removedFiles;
    }

    private function unlinkSafeTargetFile(string $realTargetRoot, string $relFile): bool
    {
        $fullPath = $realTargetRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relFile);
        if (is_link($fullPath) || !is_file($fullPath)) {
            return false;
        }
        $realFile = realpath($fullPath);

        return $realFile !== false
            && $this->isPathInside($realFile, $realTargetRoot)
            && self::invokeQuietly(static fn(): bool => unlink($realFile));
    }

    private function rmdirSafeTargetFolder(string $realTargetRoot, string $relFolder): void
    {
        $fullFolder = $realTargetRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relFolder);
        if (is_link($fullFolder) || !is_dir($fullFolder)) {
            return;
        }
        $realFolder = realpath($fullFolder);
        if ($realFolder !== false && $this->isPathInside($realFolder, $realTargetRoot)) {
            self::invokeQuietly(static fn(): bool => rmdir($realFolder));
        }
    }

    /** Discovers all modules in src/Modules and extensions/*, filters by profile, and publishes their assets. */
    public static function publishAll(string $rootDir, string $profile): int
    {
        \App\Core\Updater\Service\LegacyInMemoryFinalizerBridge::syncIfInvokedFromLegacyFinalizer($rootDir, $profile);
        $publisher = new self($rootDir . '/public/assets');
        $coreDirs = array_unique([
            ...(glob($rootDir . '/src/Modules/*/*', GLOB_ONLYDIR) ?: []),
            ...(glob($rootDir . '/src/Modules/*', GLOB_ONLYDIR) ?: []),
        ]);
        $extDirs = [];
        foreach (ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($rootDir) as $extRoot) {
            foreach (['/src/Modules', '/overlay/Modules', '/Modules'] as $modSub) {
                array_push(
                    $extDirs,
                    ...(glob($extRoot . $modSub . '/*/*', GLOB_ONLYDIR) ?: []),
                    ...(glob($extRoot . $modSub . '/*', GLOB_ONLYDIR) ?: []),
                );
            }
        }
        $totalPublished = 0;
        $publishedCoreModules = [];
        foreach ($coreDirs as $mDir) {
            $modName = self::resolvePublishableModuleName($mDir, $profile);
            if ($modName !== null) {
                $totalPublished += $publisher->publish($mDir, $modName, true);
                $publishedCoreModules[$modName] = true;
            }
        }
        foreach (array_unique($extDirs) as $mDir) {
            $modName = self::resolvePublishableModuleName($mDir, $profile);
            if ($modName !== null) {
                $totalPublished += $publisher->publish($mDir, $modName, !isset($publishedCoreModules[$modName]));
            }
        }
        $totalPublished += $publisher->publishGlobalOverlayAssets($rootDir);

        return $totalPublished;
    }

    private function publishGlobalOverlayAssets(string $rootDir): int
    {
        $realBase = is_dir($this->publicAssetsBasePath) ? realpath($this->publicAssetsBasePath) : false;
        if ($realBase === false) {
            return 0;
        }
        $count = 0;
        foreach ([ExtensionClassOverlayAutoloader::SLUG_RELEASE, ExtensionClassOverlayAutoloader::SLUG_CUSTOM] as $s) {
            $src = rtrim($rootDir, '/\\') . '/extensions/' . $s . '/public/assets';
            $dst = $realBase . DIRECTORY_SEPARATOR . $s;
            if (!is_link($src) && is_dir($src) && !is_link($dst)) {
                $realSrc = realpath($src);
                if ($realSrc !== false) {
                    $count += $this->copyDirectory($realSrc, $dst, $realSrc, $realBase);
                }
            }
        }

        return $count;
    }

    private static function resolvePublishableModuleName(string $mDir, string $profile): ?string
    {
        $manifestFile = $mDir . '/Config/module.php';
        if (is_link($mDir) || is_link($manifestFile) || !file_exists($manifestFile)) {
            return null;
        }
        $manifest = require $manifestFile;
        $allowed = is_array($manifest) ? (array) ($manifest['profiles'] ?? $manifest['allowed_profiles'] ?? []) : [];
        $lowerAllowed = array_map(static fn(mixed $p): string => strtolower((string) $p), $allowed);
        $lowerProfile = strtolower($profile);
        $matchesProfile = $lowerAllowed === []
            || in_array('all', $lowerAllowed, true)
            || in_array($lowerProfile, $lowerAllowed, true);
        $isEnabled = is_array($manifest) && ($manifest['auto_install'] ?? true) !== false && $matchesProfile;
        if (!$isEnabled) {
            return null;
        }
        $modName = (string) ($manifest['asset_dir'] ?? $manifest['name'] ?? basename($mDir));

        return preg_match(self::MODULE_NAME_PATTERN, $modName) === 1 ? $modName : null;
    }

    private function assertValidModuleName(string $moduleName): void
    {
        if (preg_match(self::MODULE_NAME_PATTERN, $moduleName) !== 1) {
            throw new InvalidArgumentException("Invalid module asset directory name '{$moduleName}'.");
        }
    }

    private function ensureSafeModulesRoot(): ?string
    {
        $base = rtrim($this->publicAssetsBasePath, '/\\');
        if (!is_dir($base)) {
            self::invokeQuietly(static fn(): bool => mkdir($base, 0755, true));
            self::invokeQuietly(static fn(): bool => chmod($base, 0755));
        }
        $realBase = realpath($base);
        if ($realBase === false) {
            return null;
        }
        $modulesRoot = $realBase . DIRECTORY_SEPARATOR . 'modules';
        if (is_link($modulesRoot)) {
            throw new InstallerException('Refusing to publish assets into symlinked modules directory.');
        }
        if (!is_dir($modulesRoot)) {
            self::invokeQuietly(static fn(): bool => mkdir($modulesRoot, 0755, true));
            self::invokeQuietly(static fn(): bool => chmod($modulesRoot, 0755));
        }
        $realModulesRoot = realpath($modulesRoot);

        return ($realModulesRoot !== false && $this->isPathInside($realModulesRoot, $realBase))
            ? $realModulesRoot
            : null;
    }

    /** Recursively copies source directory content while skipping symlinks and PHP scripts. */
    private function copyDirectory(
        string $source, string $target, string $realSourceRoot, string $realTargetRoot,
    ): int {
        $endpoints = $this->prepareCopyEndpoints($source, $target, $realSourceRoot, $realTargetRoot);
        $items = $endpoints !== null ? scandir($endpoints[0]) : false;
        if ($endpoints === null || $items === false) {
            return 0;
        }
        [$realSource, $realTarget] = $endpoints;
        $count = 0;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $srcPath = $realSource . DIRECTORY_SEPARATOR . $item;
            $dstPath = $realTarget . DIRECTORY_SEPARATOR . $item;
            if (is_link($srcPath) || is_link($dstPath)) {
                continue;
            }
            if (is_dir($srcPath)) {
                $count += $this->copyDirectory($srcPath, $dstPath, $realSourceRoot, $realTargetRoot);
            } elseif (is_file($srcPath) && !$this->isBlockedAssetFilename($item)) {
                $this->copyFileIfChanged($srcPath, $dstPath);
                $count++;
            }
        }

        return $count;
    }

    /** @return array{0: string, 1: string}|null */
    private function prepareCopyEndpoints(
        string $source, string $target, string $realSourceRoot, string $realTargetRoot,
    ): ?array {
        if (is_link($source) || is_link($target)) {
            return null;
        }
        if (!is_dir($target)) {
            self::invokeQuietly(static fn(): bool => mkdir($target, 0755, true));
            self::invokeQuietly(static fn(): bool => chmod($target, 0755));
        }
        $realSource = realpath($source);
        $realTarget = realpath($target);
        if ($realSource === false || $realTarget === false) {
            return null;
        }
        $insideBounds = $this->isPathInside($realSource, $realSourceRoot, true)
            && $this->isPathInside($realTarget, $realTargetRoot);

        return $insideBounds ? [$realSource, $realTarget] : null;
    }

    private function isBlockedAssetFilename(string $filename): bool
    {
        return preg_match(self::BLOCKED_ASSET_PATTERN, $filename) === 1;
    }

    private function isPathInside(string $candidateRealPath, string $rootRealPath, bool $allowEqual = false): bool
    {
        $normalizedCandidate = rtrim(str_replace('\\', '/', $candidateRealPath), '/');
        $normalizedRoot = rtrim(str_replace('\\', '/', $rootRealPath), '/');
        if (DIRECTORY_SEPARATOR === '\\') {
            $normalizedCandidate = strtolower($normalizedCandidate);
            $normalizedRoot = strtolower($normalizedRoot);
        }
        if ($allowEqual && $normalizedCandidate === $normalizedRoot) {
            return true;
        }

        return str_starts_with($normalizedCandidate, $normalizedRoot . '/');
    }

    private function copyFileIfChanged(string $srcPath, string $dstPath): void
    {
        if (is_link($srcPath) || is_link($dstPath)) {
            return;
        }
        $srcMtime = filemtime($srcPath);
        $srcSize = filesize($srcPath);
        $needsCopy = !file_exists($dstPath) || filemtime($dstPath) !== $srcMtime || filesize($dstPath) !== $srcSize;
        if ($needsCopy && is_writable(dirname($dstPath)) && (!file_exists($dstPath) || is_writable($dstPath))) {
            self::invokeQuietly(static fn(): bool => copy($srcPath, $dstPath));
            SafeDirectory::markPublicAssetReadable($dstPath);
            if ($srcMtime !== false) {
                self::invokeQuietly(static fn(): bool => touch($dstPath, $srcMtime));
            }
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function invokeQuietly(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /** @param list<string> $files @param list<string> $folders */
    private function collectOrphanedEntries(
        string $sourceRoot, string $targetRoot, string $relativeDir, array &$files, array &$folders,
    ): void {
        $currentTarget = $relativeDir === '' ? $targetRoot : $targetRoot . DIRECTORY_SEPARATOR . $relativeDir;
        $items = (!is_link($currentTarget) && is_dir($currentTarget)) ? scandir($currentTarget) : false;
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item !== '.' && $item !== '..') {
                $relPath = $relativeDir === '' ? $item : $relativeDir . '/' . $item;
                $this->inspectTargetEntry($sourceRoot, $targetRoot, $relPath, $files, $folders);
            }
        }
    }

    /** @param list<string> $files @param list<string> $folders */
    private function inspectTargetEntry(
        string $sourceRoot, string $targetRoot, string $relPath, array &$files, array &$folders,
    ): void {
        $normalizedRel = str_replace('/', DIRECTORY_SEPARATOR, $relPath);
        $srcPath = $sourceRoot . DIRECTORY_SEPARATOR . $normalizedRel;
        $dstPath = $targetRoot . DIRECTORY_SEPARATOR . $normalizedRel;
        if (is_link($dstPath)) {
            return;
        }

        if (is_dir($dstPath)) {
            $this->collectOrphanedEntries($sourceRoot, $targetRoot, $relPath, $files, $folders);
            if (is_link($srcPath) || !is_dir($srcPath)) {
                $folders[] = $relPath;
            }
            return;
        }

        $isBlocked = $this->isBlockedAssetFilename(basename($dstPath));
        if (is_file($dstPath) && ($isBlocked || is_link($srcPath) || !is_file($srcPath))) {
            $files[] = $relPath;
        }
    }
}
