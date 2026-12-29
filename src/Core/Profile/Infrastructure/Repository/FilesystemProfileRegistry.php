<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Profile\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Profile\Domain\Model\Profile;
use App\Core\Profile\Domain\Repository\ProfileRegistryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierDescriptor;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Filesystem Profile Registry backed by `config/tiers.php`, `profiles/`, and extension tier directories.
 *
 * @package App\Core\Profile\Infrastructure\Repository
 */
final readonly class FilesystemProfileRegistry implements ProfileRegistryInterface
{
    private const string PROFILES_SUBDIR = '/profiles/';

    public function __construct(private string $appBasePath) {}

    public function get(string $name): ?Profile
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9_-]/', '', $name);
        if ($sanitized === '' || $sanitized === null || !is_dir($this->appBasePath)) {
            return null;
        }

        $physical = TierRegistry::discoverPhysical($this->appBasePath);
        $desc = $physical[strtolower($sanitized)] ?? TierRegistry::descriptor($sanitized, $this->appBasePath);
        $tier = $desc !== null ? AppTier::tryFromProfile($desc->name) : AppTier::tryFromProfile($sanitized);
        $canonical = $desc !== null ? $desc->name : ($tier?->profileName() ?? $sanitized);
        $profileDir = $this->resolveProfileDirectory($canonical, $desc);
        if ($profileDir === null) {
            return null;
        }
        $sqlPath = ($desc !== null && $desc->sqlDir !== '')
            ? $this->resolveSqlPath($desc->sqlDir, $profileDir)
            : ($profileDir . '/sql');

        return new Profile(
            name: $canonical,
            label: $desc !== null ? $desc->displayName : ($tier?->displayName() ?? ucfirst($canonical)),
            basePath: $profileDir,
            sqlPath: $sqlPath,
            configPath: $profileDir . '/config',
            viewsPath: $profileDir . '/resources/views',
            srcPath: $profileDir . '/src'
        );
    }

    public function has(string $name): bool
    {
        return $this->get($name) !== null;
    }

    /** @return array<string, Profile> */
    public function all(): array
    {
        if (!is_dir($this->appBasePath)) {
            return [];
        }
        $profiles = [];
        $profilesDir = $this->appBasePath . '/profiles';
        if (is_dir($profilesDir)) {
            foreach (\Yiisoft\Files\FileHelper::findDirectories($profilesDir, ['recursive' => false]) as $dirPath) {
                $entry = basename($dirPath);
                $profile = $this->get($entry);
                if ($profile !== null) {
                    $profiles[$entry] = $profile;
                }
            }
        }
        foreach (TierRegistry::discoverPhysical($this->appBasePath) as $slug => $desc) {
            if (!isset($profiles[$slug])) {
                $extProfile = $this->get($desc->name);
                if ($extProfile !== null) {
                    $profiles[$slug] = $extProfile;
                }
            }
        }

        return $profiles;
    }

    private function resolveProfileDirectory(string $canonical, ?TierDescriptor $desc): ?string
    {
        $root = rtrim($this->appBasePath, '/\\');
        $defaultProfileDir = $root . self::PROFILES_SUBDIR . $canonical;
        $resolved = is_dir($defaultProfileDir) ? $defaultProfileDir : null;
        if ($resolved === null && $desc !== null && $desc->extensionDir !== null) {
            $extRoot = is_dir($desc->extensionDir)
                ? rtrim($desc->extensionDir, '/\\')
                : $root . '/' . trim($desc->extensionDir, '/\\');
            $candidate = $extRoot . '/tiers/' . $desc->name;
            $resolved = is_dir($candidate) ? $candidate : null;
        }
        if ($resolved === null && $desc !== null && is_file($root . '/config/tiers.php')) {
            $sqlCandidate = $desc->sqlDir !== '' ? $root . '/' . ltrim($desc->sqlDir, '/\\') : '';
            $resolved = ($sqlCandidate !== '' && is_dir($sqlCandidate)) ? dirname($sqlCandidate) : $defaultProfileDir;
        }

        return $resolved;
    }

    private function resolveSqlPath(string $sqlDir, string $profileDir): string
    {
        $isAbs = str_starts_with($sqlDir, '/') || preg_match('/^[a-zA-Z]:[\/\\\\]/', $sqlDir) === 1;
        if ($isAbs) {
            return $sqlDir;
        }
        $candidate = rtrim($this->appBasePath, '/\\') . '/' . ltrim($sqlDir, '/\\');

        return is_dir($candidate) ? $candidate : ($profileDir . '/sql');
    }
}
