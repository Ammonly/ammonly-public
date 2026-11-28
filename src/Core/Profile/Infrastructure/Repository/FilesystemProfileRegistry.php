<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Profile\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Profile\Domain\Model\Profile;
use App\Core\Profile\Domain\Repository\ProfileRegistryInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Filesystem Profile Registry.
 *
 * Discovers and builds profile metadata from the root `profiles/` directory structure.
 *
 * @package App\Core\Profile\Infrastructure\Repository
 */
final readonly class FilesystemProfileRegistry implements ProfileRegistryInterface
{
    /**
     * FilesystemProfileRegistry constructor.
     *
     * @param string $appBasePath Absolute path to application root directory.
     */
    public function __construct(
        private string $appBasePath
    ) {
    }

    public function get(string $name): ?Profile
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9_-]/', '', $name);
        if ($sanitized === '') {
            return null;
        }

        $tier = AppTier::tryFromProfile($sanitized);
        $canonical = $tier?->profileName() ?? $sanitized;
        $profileDir = $this->appBasePath . '/profiles/' . $canonical;
        if (!is_dir($profileDir)) {
            return null;
        }

        return new Profile(
            name: $canonical,
            label: $tier?->displayName() ?? ucfirst($canonical),
            basePath: $profileDir,
            sqlPath: $profileDir . '/sql',
            configPath: $profileDir . '/config',
            viewsPath: $profileDir . '/resources/views',
            srcPath: $profileDir . '/src'
        );
    }

    public function has(string $name): bool
    {
        return $this->get($name) !== null;
    }

    /**
     * @return array<string, Profile>
     */
    public function all(): array
    {
        $profilesDir = $this->appBasePath . '/profiles';
        if (!is_dir($profilesDir)) {
            return [];
        }

        $dirs = \Yiisoft\Files\FileHelper::findDirectories($profilesDir, ['recursive' => false]);
        $profiles = [];
        foreach ($dirs as $dirPath) {
            $entry = basename($dirPath);
            $profile = $this->get($entry);
            if ($profile !== null) {
                $profiles[$entry] = $profile;
            }
        }

        return $profiles;
    }
}
