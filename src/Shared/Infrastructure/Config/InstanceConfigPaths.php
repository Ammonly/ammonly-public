<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;

/**
 * Canonical path resolver for the application configuration directory (`config/`).
 *
 * Centralizes filesystem locations for writable instance settings (`config/settings/`),
 * read-only route definitions (`config/routes/`), and signed update verification keys
 * (`config/updater/`), ensuring identical topology-independent structure across single-server,
 * multi-server, and container deployments.
 *
 * @package App\Shared\Infrastructure\Config
 */
final class InstanceConfigPaths implements ResettableCacheInterface
{
    public const string CONFIG_DIR = '/config';
    public const string SETTINGS_DIR = '/config/settings';
    public const string ROUTES_DIR = '/config/routes';
    public const string UPDATER_DIR = '/config/updater';

    public const string DATABASE_FILE = '/config/settings/database.php';
    public const string DATABASE_EXAMPLE_FILE = '/config/settings/database.example.php';

    public const string SECURITY_FILE = '/config/settings/security.php';
    public const string SECURITY_EXAMPLE_FILE = '/config/settings/security.example.php';

    public const string API_FILE = '/config/settings/api.php';
    public const string API_EXAMPLE_FILE = '/config/settings/api.example.php';

    public const string INTEGRATIONS_FILE = '/config/settings/integrations.php';
    public const string INTEGRATIONS_EXAMPLE_FILE = '/config/settings/integrations.example.php';

    public const string INSTALLED_FILE = '/config/settings/installed.php';
    public const string INSTALLED_EXAMPLE_FILE = '/config/settings/installed.example.php';

    public const string UPDATER_KEYRING_FILE = '/config/updater/keyring.json';

    private static ?string $customRootDir = null;

    public static function resetMemoryState(): void
    {
        self::$customRootDir = null;
    }

    /**
     * Overrides the application root directory (primarily for isolated unit testing).
     */
    public static function setRootDir(?string $rootDir): void
    {
        self::$customRootDir = $rootDir !== null && trim($rootDir) !== ''
            ? rtrim(str_replace('\\', '/', $rootDir), '/')
            : null;
    }

    /**
     * Resolves the canonical application root directory without trailing slash.
     */
    public static function rootDir(?string $explicitRoot = null): string
    {
        if ($explicitRoot !== null && trim($explicitRoot) !== '') {
            return rtrim(str_replace('\\', '/', $explicitRoot), '/');
        }

        if (self::$customRootDir !== null) {
            return self::$customRootDir;
        }

        return rtrim(str_replace('\\', '/', dirname(__DIR__, 4)), '/');
    }

    public static function settingsDir(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::SETTINGS_DIR;
    }

    public static function routesDir(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::ROUTES_DIR;
    }

    public static function databaseFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::DATABASE_FILE;
    }

    public static function databaseExampleFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::DATABASE_EXAMPLE_FILE;
    }

    public static function securityFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::SECURITY_FILE;
    }

    public static function securityExampleFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::SECURITY_EXAMPLE_FILE;
    }

    public static function apiFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::API_FILE;
    }

    public static function apiExampleFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::API_EXAMPLE_FILE;
    }

    public static function integrationsFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::INTEGRATIONS_FILE;
    }

    public static function integrationsExampleFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::INTEGRATIONS_EXAMPLE_FILE;
    }

    public static function installedFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::INSTALLED_FILE;
    }

    public static function installedExampleFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::INSTALLED_EXAMPLE_FILE;
    }

    public static function updaterKeyringFile(?string $rootDir = null): string
    {
        return self::rootDir($rootDir) . self::UPDATER_KEYRING_FILE;
    }

    /**
     * Checks whether the application instance has completed installation (`config/settings/installed.php`).
     */
    public static function isInstalled(?string $rootDir = null): bool
    {
        $installedPath = self::installedFile($rootDir);
        if (!is_file($installedPath)) {
            return false;
        }

        $data = (static fn(string $path): mixed => require $path)($installedPath);

        return is_array($data) && ($data['installed'] ?? false) === true;
    }
}
