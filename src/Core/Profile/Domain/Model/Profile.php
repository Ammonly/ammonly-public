<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Profile\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Profile Value Object.
 *
 * Represents an isolated application deployment profile with dedicated SQL, DI config, and view overrides.
 *
 * @package App\Core\Profile\Domain\Model
 */
final readonly class Profile
{
    /**
     * Profile constructor.
     *
     * @param string $name       Profile machine name (e.g. 'admin', 'user').
     * @param string $label      Human-readable profile title.
     * @param string $basePath   Root filesystem directory for the profile.
     * @param string $sqlPath    Directory containing profile SQL datasets and seeders.
     * @param string $configPath Directory containing profile DI configuration.
     * @param string $viewsPath  Directory containing profile Twig template overrides.
     * @param string $srcPath    Directory containing profile PHP classes.
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $basePath,
        public string $sqlPath,
        public string $configPath,
        public string $viewsPath,
        public string $srcPath
    ) {
    }

    /**
     * Checks if the profile has custom DI configuration.
     *
     * @return bool True if di.php exists.
     */
    public function hasDiConfig(): bool
    {
        return file_exists($this->configPath . '/di.php');
    }

    /**
     * Checks if the profile has custom parameters configuration.
     *
     * @return bool True if params.php exists.
     */
    public function hasParamsConfig(): bool
    {
        return file_exists($this->configPath . '/params.php');
    }

    /**
     * Checks if the profile has custom Twig views.
     *
     * @return bool True if views directory exists.
     */
    public function hasViews(): bool
    {
        return is_dir($this->viewsPath);
    }
}
