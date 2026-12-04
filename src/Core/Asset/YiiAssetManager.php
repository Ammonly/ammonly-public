<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;

/**
 * YiiAssetManager.
 *
 * Provides high-performance asset URL generation with automatic content-hash cache busting
 * and strict public web-root boundary confinement.
 *
 * @package App\Core\Asset
 */
final class YiiAssetManager implements AssetManagerInterface, ResettableCacheInterface
{
    /** @var array<string, string> In-memory hash cache */
    private static array $hashCache = [];

    /** @var array<string, string> In-memory SRI hash cache */
    private static array $sriCache = [];

    /**
     * YiiAssetManager constructor.
     *
     * @param string $publicPath Absolute path to public web root.
     */
    public function __construct(private readonly string $publicPath)
    {
    }

    /**
     * Resolves a public asset path into a versioned URL with automated cache busting.
     *
     * @param string $path Asset path relative to public directory.
     * @return string Versioned asset URL.
     */
    public function getAssetUrl(string $path): string
    {
        $cleanPath = '/' . ltrim($path, '/');
        $safePath = $this->resolveSafePublicFilePath($path);
        if ($safePath === null) {
            return $cleanPath;
        }

        if (isset(self::$hashCache[$safePath])) {
            return $cleanPath . '?v=' . self::$hashCache[$safePath];
        }

        $digest = hash_file('xxh128', $safePath);
        $hash = $digest !== false
            ? substr($digest, 0, 12)
            : substr(hash('sha256', ((int) filemtime($safePath)) . ':' . ((int) filesize($safePath))), 0, 12);
        self::$hashCache[$safePath] = $hash;

        return $cleanPath . '?v=' . $hash;
    }

    /**
     * {@inheritdoc}
     */
    public function getAssetIntegrity(string $path): ?string
    {
        $safePath = $this->resolveSafePublicFilePath($path);
        if ($safePath === null) {
            return null;
        }
        if (isset(self::$sriCache[$safePath])) {
            return self::$sriCache[$safePath];
        }

        $rawHash = hash_file('sha384', $safePath, true);
        $hash = $rawHash !== false ? 'sha384-' . base64_encode($rawHash) : null;
        if ($hash !== null) {
            self::$sriCache[$safePath] = $hash;
        }

        return $hash;
    }

    /**
     * Resets static asset hash caches via ResettableCacheInterface contract.
     */
    public static function resetMemoryState(): void
    {
        self::resetCache();
    }

    /**
     * Resets hash cache for testing.
     */
    public static function resetCache(): void
    {
        self::$hashCache = [];
        self::$sriCache = [];
    }

    private function resolveSafePublicFilePath(string $path): ?string
    {
        if (str_contains($path, "\0") || str_contains($path, '\\') || str_contains($path, '..')) {
            return null;
        }

        $realPublic = realpath($this->publicPath);
        $realFile = $realPublic !== false
            ? realpath($realPublic . DIRECTORY_SEPARATOR . ltrim($path, '/'))
            : false;
        if ($realPublic === false || $realFile === false || !is_file($realFile)) {
            return null;
        }

        $rootPrefix = rtrim($realPublic, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($realFile, $rootPrefix) ? $realFile : null;
    }
}
