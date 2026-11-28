<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;

/**
 * Centralized API Authentication Configuration Loader.
 *
 * Provides static cached access to system Bearer token configuration stored in
 * `config/settings/api.php` (with `SYSTEM_API_TOKEN` environment variable precedence).
 *
 * @package App\Shared\Infrastructure\Config
 */
final class ApiAuthConfigLoader implements ResettableCacheInterface
{
    /** @var array<string, mixed>|null */
    private static ?array $cachedFileConfig = null;

    /** @var array<string, mixed>|null */
    private static ?array $config = null;

    public static function resetMemoryState(): void
    {
        self::reset();
    }

    /**
     * Loads and caches API authentication configuration from `config/settings/api.php`.
     *
     * @return array<string, mixed> Configuration dictionary.
     */
    public static function load(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }

        $apiFile = InstanceConfigPaths::apiFile();
        if (!file_exists($apiFile)) {
            self::$config = [];
        } elseif (self::$cachedFileConfig !== null) {
            self::$config = self::$cachedFileConfig;
        } else {
            $loaded = (static fn(string $f): mixed => require $f)($apiFile);
            self::$cachedFileConfig = is_array($loaded) ? $loaded : [];
            self::$config = self::$cachedFileConfig;
        }

        return self::$config;
    }

    /**
     * Resolves the system API Bearer token.
     *
     * @return string System Bearer token string.
     */
    public static function getSystemApiToken(): string
    {
        if (self::$config !== null && array_key_exists('system_api_token', self::$config)) {
            return (string) self::$config['system_api_token'];
        }

        $envToken = (string) ($_ENV['SYSTEM_API_TOKEN'] ?? getenv('SYSTEM_API_TOKEN') ?: '');
        if ($envToken !== '') {
            return $envToken;
        }

        $config = self::load();

        return (string) ($config['system_api_token'] ?? '');
    }

    /**
     * Injects custom configuration (for testing).
     *
     * @param array<string, mixed>|null $config Configuration array or null.
     */
    public static function setConfig(?array $config): void
    {
        self::$config = $config;
    }

    /**
     * Resets cached state (for testing).
     */
    public static function reset(): void
    {
        self::$config = null;
        self::$cachedFileConfig = null;
    }
}
