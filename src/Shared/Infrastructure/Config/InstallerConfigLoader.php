<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use PDO;

/**
 * Aggregates database, domain, and bootstrap integration settings from
 * `config/settings/{database,api,integrations}.php` with `.example.php` fallbacks.
 */
final class InstallerConfigLoader implements ResettableCacheInterface
{
    /** @var array<string, array<string, mixed>> */
    private static array $fileLoadedData = [];
    /** @var array<string, mixed>|null */
    private static ?array $cachedFileConfig = null;
    /** @var array<string, mixed>|null */
    private static ?array $config = null;

    public static function resetMemoryState(): void
    {
        self::reset();
        if (($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? '') === 'test') {
            self::$config = ['db' => []];
        }
    }

    /** @return array<string, mixed> */
    public static function load(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }

        $dbFile = self::resolveReadableFile(
            InstanceConfigPaths::databaseFile(),
            InstanceConfigPaths::databaseExampleFile()
        );
        if ($dbFile === null) {
            self::$config = [];
            return self::$config;
        }

        if (self::$cachedFileConfig === null) {
            self::$cachedFileConfig = self::loadSettingsFiles($dbFile);
        }
        self::$config = self::$cachedFileConfig;

        if (isset(self::$config['db']) && is_array(self::$config['db'])) {
            self::$config['db'] = self::applyEnvironmentOverrides(self::$config['db']);
        }

        return self::$config;
    }

    /**
     * Resolves database connection configuration for a specific application tier.
     *
     * Supports optional per-tier database connection overrides (`db.tiers.{tier}`, `tier_dbs.{tier}`,
     * or `tier_db_users.{tier}`) while defaulting to the primary unified database (`db`).
     *
     * @param AppTier                   $tier   Target application tier.
     * @param array<string, mixed>|null $config Optional preloaded configuration dictionary.
     * @return array<string, mixed> Tier-specific database connection configuration.
     */
    public static function resolveTierDbConfig(AppTier $tier, ?array $config = null): array
    {
        $rootConfig = $config ?? self::load();
        $baseDb = is_array($rootConfig['db'] ?? null) ? $rootConfig['db'] : [];
        $tierKey = $tier->value;

        $tierOverride = [];
        if (isset($baseDb['tiers'][$tierKey]) && is_array($baseDb['tiers'][$tierKey])) {
            $tierOverride = $baseDb['tiers'][$tierKey];
        } elseif (isset($rootConfig['tier_dbs'][$tierKey]) && is_array($rootConfig['tier_dbs'][$tierKey])) {
            $tierOverride = $rootConfig['tier_dbs'][$tierKey];
        }

        unset($baseDb['tiers'], $baseDb['schema_admin']);
        $resolved = array_replace($baseDb, $tierOverride);

        $tierUsers = is_array($rootConfig['tier_db_users'][$tierKey] ?? null)
            ? $rootConfig['tier_db_users'][$tierKey]
            : [];
        if (isset($tierUsers['username']) || isset($tierUsers['user'])) {
            $resolved['username'] = (string) ($tierUsers['username'] ?? $tierUsers['user']);
        }
        if (isset($tierUsers['password']) || isset($tierUsers['pass'])) {
            $resolved['password'] = (string) ($tierUsers['password'] ?? $tierUsers['pass']);
        }
        if (isset($tierUsers['dbname']) && is_string($tierUsers['dbname']) && $tierUsers['dbname'] !== '') {
            $resolved['dbname'] = $tierUsers['dbname'];
        }

        $profilePrefix = self::resolveProfilePrefixFromEnv();
        if ($profilePrefix !== null && $profilePrefix === $tier->prefix()) {
            $resolved = self::applyEnvironmentOverrides($resolved, $tier);
        }

        $resolved['table_prefix'] = $tier->prefix();

        return $resolved;
    }

    /**
     * Opens a configured MySQL/MariaDB PDO connection from an `InstallerConfigLoader` DB array.
     *
     * @param array<string, mixed> $dbConfig
     */
    public static function connectPdo(array $dbConfig): PDO
    {
        $host = (string) ($dbConfig['host'] ?? '127.0.0.1');
        $port = (int) ($dbConfig['port'] ?? 3306);
        $dbname = (string) ($dbConfig['dbname'] ?? $dbConfig['database'] ?? 'ammonly_dev');
        $user = (string) ($dbConfig['username'] ?? 'root');
        $pass = (string) ($dbConfig['password'] ?? '');
        $charset = (string) ($dbConfig['charset'] ?? 'utf8mb4');

        return new PDO(
            "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    /**
     * Resolves effective runtime table prefix from configuration or active tier context.
     *
     * @param array<string, mixed> $db Optional database configuration dictionary.
     * @return string Canonical table prefix ('p_', 'h_', 'c_', or 's_').
     */
    public static function resolveRuntimeTablePrefix(array $db = []): string
    {
        return self::resolveTablePrefix($db);
    }

    /**
     * Determines whether the current context is running under CRM/user profile.
     */
    public static function isUserContext(): bool
    {
        $profilePrefix = self::resolveProfilePrefixFromEnv();
        if ($profilePrefix !== null) {
            return self::isCrmWorkloadTier(AppTier::tryFromPrefix($profilePrefix));
        }

        $host = ClientIpResolver::fromEnvironment()->resolveServerHost($_SERVER);
        if ($host !== '' && (new TrustedDomainService())->isHostTrusted($host)) {
            return self::isCrmWorkloadTier(AppTier::tryFromHost($host));
        }

        return false;
    }

    private static function isCrmWorkloadTier(?AppTier $tier): bool
    {
        if ($tier === null || $tier->isControlPlane() || $tier->hasCapability('company_isolation')) {
            return false;
        }
        $desc = TierRegistry::descriptor($tier->value);
        $isCmsTier = $desc !== null && ($desc->hasCapability('cms') || $desc->exposesGuestPlane());

        return !$isCmsTier;
    }

    /**
     * Injects custom configuration dictionary (primarily for unit testing).
     *
     * @param array<string, mixed>|null $config Configuration array or null.
     */
    public static function setConfig(?array $config): void
    {
        self::$config = $config;
    }

    /**
     * Resets cached config state (primarily for unit testing).
     */
    public static function reset(): void
    {
        self::$config = null;
        self::$cachedFileConfig = null;
        self::$fileLoadedData = [];
    }

    private static function resolveReadableFile(string $primaryPath, string $fallbackPath): ?string
    {
        if (file_exists($primaryPath)) {
            return $primaryPath;
        }

        return file_exists($fallbackPath) ? $fallbackPath : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadSettingsFiles(string $dbFile): array
    {
        $merged = [
            'users' => [],
            'defaults' => ['with_optional' => false, 'with_test' => false],
        ];
        $merged = array_replace_recursive($merged, self::loadFile($dbFile));

        $integrationsFile = self::resolveReadableFile(
            InstanceConfigPaths::integrationsFile(),
            InstanceConfigPaths::integrationsExampleFile()
        );
        if ($integrationsFile !== null) {
            $merged = array_replace_recursive($merged, self::loadFile($integrationsFile));
        }

        $apiFile = self::resolveReadableFile(
            InstanceConfigPaths::apiFile(),
            InstanceConfigPaths::apiExampleFile()
        );
        if ($apiFile !== null) {
            $apiData = self::loadFile($apiFile);
            unset($apiData['system_api_token']);
            $merged = array_replace_recursive($merged, $apiData);
            self::mirrorDomainTierUrlsToSync($merged);
        }

        return $merged;
    }

    /**
     * Mirrors `domains.tiers.{tier}` entries to `sync.{tier}_url` for inter-tier sync services.
     *
     * @param array<string, mixed> &$config
     */
    private static function mirrorDomainTierUrlsToSync(array &$config): void
    {
        $tierUrls = $config['domains']['tiers'] ?? null;
        if (!is_array($tierUrls)) {
            return;
        }

        foreach ($tierUrls as $tierName => $url) {
            if (is_string($tierName) && is_string($url) && trim($url) !== '') {
                $syncKey = strtolower($tierName) . '_url';
                if (!isset($config['sync'][$syncKey]) || trim((string) $config['sync'][$syncKey]) === '') {
                    $config['sync'][$syncKey] = rtrim(trim($url), '/');
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadFile(string $filePath): array
    {
        if (isset(self::$fileLoadedData[$filePath])) {
            return self::$fileLoadedData[$filePath];
        }

        if (!file_exists($filePath)) {
            return [];
        }

        $loaded = (static fn(string $f): mixed => require $f)($filePath);
        if (is_array($loaded)) {
            self::$fileLoadedData[$filePath] = $loaded;
        }

        return is_array($loaded) ? $loaded : [];
    }

    /**
     * @param array<string, mixed> $db Base database configuration dictionary.
     * @return array<string, mixed> Enriched database configuration.
     */
    private static function applyEnvironmentOverrides(array $db, ?AppTier $targetTier = null): array
    {
        $envHost = self::readFirstEnvValue('DB_HOST');
        if ($envHost !== null && $envHost !== '') {
            $db['host'] = $envHost;
        }

        $envPort = self::readFirstEnvValue('DB_PORT');
        if ($envPort !== null && is_numeric($envPort)) {
            $db['port'] = (int) $envPort;
        }

        $envUser = self::readFirstEnvValue('DB_USER', 'DB_USERNAME');
        $envUserTier = null;
        if (
            $envUser !== null
            && preg_match('/^usr_([a-z0-9_]+)$/', $envUser, $tierMatch) === 1
            && $tierMatch[1] !== 'schema_admin'
        ) {
            $envUserTier = AppTier::tryFrom($tierMatch[1])
                ?? AppTier::tryFrom(str_replace('_', '-', $tierMatch[1]));
        }
        $isForeignTierUser = $targetTier !== null && $envUserTier !== null && $envUserTier !== $targetTier;
        if (!$isForeignTierUser && $envUser !== null && $envUser !== '') {
            $db['username'] = $envUser;
        }

        $envPass = self::readFirstEnvValue('DB_PASS', 'DB_PASSWORD');
        if (!$isForeignTierUser && $envPass !== null) {
            $db['password'] = $envPass;
        }

        $db['table_prefix'] = self::resolveTablePrefix($db);
        $configured = is_string($db['dbname'] ?? null) ? $db['dbname'] : null;
        $db['dbname'] = self::resolveTargetDbName($configured);

        return $db;
    }

    private static function readFirstEnvValue(string ...$keys): ?string
    {
        foreach ($keys as $key) {
            $val = $_ENV[$key] ?? null;
            if (is_string($val) && ($val !== '' || str_contains($key, 'PASS'))) {
                return $val;
            }
            $sysVal = getenv($key);
            if ($sysVal !== false && ($sysVal !== '' || str_contains($key, 'PASS') && isset($_ENV[$key]))) {
                return (string) $sysVal;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $db
     */
    private static function resolveTablePrefix(array $db): string
    {
        $envPrefix = $_ENV['TABLE_PREFIX']
            ?? (getenv('TABLE_PREFIX') ?: ($_ENV['DB_PREFIX'] ?? (getenv('DB_PREFIX') ?: null)));
        if (is_string($envPrefix) && $envPrefix !== '') {
            return $envPrefix;
        }

        $contextPrefix = self::resolveTierPrefixFromContext();
        $fallback = (isset($db['table_prefix']) && $db['table_prefix'] !== '')
            ? (string) $db['table_prefix']
            : (new TierPrefixResolver())->resolvePrefix();

        return $contextPrefix ?? $fallback;
    }

    private static function resolveTierPrefixFromContext(): ?string
    {
        $profilePrefix = self::resolveProfilePrefixFromEnv();
        if ($profilePrefix !== null) {
            return $profilePrefix;
        }

        return self::resolvePrefixFromHttp();
    }

    private static function resolveProfilePrefixFromEnv(): ?string
    {
        return AppTier::tryFromConfiguredProfile()?->prefix();
    }

    private static function resolvePrefixFromHttp(): ?string
    {
        $host = ClientIpResolver::fromEnvironment()->resolveServerHost($_SERVER);
        $tier = AppTier::tryFromHost($host);
        if ($tier !== null) {
            return $tier->prefix();
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');

        return $uri !== '' ? AppTier::fromPath($uri)->prefix() : null;
    }

    private static function resolveTargetDbName(?string $configuredDbName = null): string
    {
        $envDbName = $_ENV['DB_NAME'] ?? (getenv('DB_NAME') ?: null);
        if (is_string($envDbName) && $envDbName !== '') {
            return $envDbName;
        }

        return ($configuredDbName !== null && $configuredDbName !== '') ? $configuredDbName : 'ammonly_dev';
    }
}
