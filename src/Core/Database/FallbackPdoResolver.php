<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use Exception;
use PDO;

/**
 * Fallback PDO Connection Resolver.
 *
 * Resolves tier-scoped and privileged schema-admin PDO connections against the unified
 * single database (ammonly_dev) from the instance configuration files.
 *
 * @package App\Core\Database
 */
final class FallbackPdoResolver implements ResettableCacheInterface
{
    private const string DEFAULT_DB_NAME = 'ammonly_dev';

    /** @var array<string, PDO> */
    private static array $tierConnections = [];

    /** @var array<string, PDO> */
    private static array $resolvedConnections = [];

    private static ?PDO $schemaAdminConnection = null;

    public static function resetMemoryState(): void
    {
        self::$tierConnections = [];
        self::$resolvedConnections = [];
        self::$schemaAdminConnection = null;
    }

    /**
     * Resolves a tier-scoped PDO connection when the fallback connection is MySQL,
     * falling back to $fallbackPdo in SQLite/mock test environments or when unavailable.
     */
    public static function resolveTierConnection(AppTier $tier, PDO $fallbackPdo): PDO
    {
        try {
            if ((string) $fallbackPdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return $fallbackPdo;
            }

            return self::$tierConnections[$tier->value] ?? self::openTierConnection($tier, $fallbackPdo);
        } catch (Exception $e) {
            error_log('FallbackPdoResolver tier connection fallback: ' . $e->getMessage());

            return $fallbackPdo;
        }
    }

    private static function openTierConnection(AppTier $tier, PDO $fallbackPdo): PDO
    {
        $dbParams = InstallerConfigLoader::resolveTierDbConfig($tier);
        if ($dbParams === []) {
            return $fallbackPdo;
        }
        if (empty($dbParams['dbname'])) {
            $dbParams['dbname'] = self::DEFAULT_DB_NAME;
        }
        $resolved = (new MultiDbRouter([$tier->value => $dbParams]))->getConnection($tier->value);
        self::$tierConnections[$tier->value] = $resolved;

        return $resolved;
    }

    /**
     * Resolves a privileged schema/DDL PDO connection (`usr_schema_admin` or CLI admin override)
     * on MySQL, falling back cleanly to `$fallbackPdo` in SQLite/unit tests or when unconfigured.
     */
    public static function resolveSchemaAdminConnection(
        ?PDO $fallbackPdo = null,
        ?string $adminUser = null,
        ?string $adminPass = null
    ): ?PDO {
        try {
            if ($fallbackPdo !== null && (string) $fallbackPdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return $fallbackPdo;
            }

            return self::openSchemaAdminConnection($fallbackPdo, trim((string) ($adminUser ?? '')), $adminPass);
        } catch (Exception $e) {
            error_log('FallbackPdoResolver schema admin connection fallback: ' . $e->getMessage());

            return $fallbackPdo;
        }
    }

    private static function openSchemaAdminConnection(
        ?PDO $fallbackPdo,
        string $explicitUser,
        ?string $adminPass
    ): ?PDO {
        $hasExplicitOverrides = $explicitUser !== '' || $adminPass !== null;
        if (!$hasExplicitOverrides && self::$schemaAdminConnection !== null) {
            return self::$schemaAdminConnection;
        }

        $dbParams = self::buildSchemaAdminDbParams($explicitUser, $adminPass);
        if ($dbParams === null) {
            return $fallbackPdo;
        }

        $connection = (new MultiDbRouter(['schema_admin' => $dbParams]))->getConnection('schema_admin');
        if (!$hasExplicitOverrides) {
            self::$schemaAdminConnection = $connection;
        }

        return $connection;
    }

    /**
     * Resolves default PDO connection within unified single database (ammonly_dev) or returns null on failure.
     */
    public static function resolveDefaultConnection(): ?PDO
    {
        return self::resolveConnection('default');
    }

    /**
     * Resolves CRM tier PDO connection within unified single database (ammonly_dev).
     */
    public static function resolveUserConnection(): ?PDO
    {
        return self::resolveConnection('crm');
    }

    /**
     * Resolves CRM tier PDO connection (alias for backward compatibility).
     */
    public static function resolveClientConnection(): ?PDO
    {
        return self::resolveConnection('crm');
    }

    /**
     * Resolves Panel tier PDO connection within unified single database (ammonly_dev).
     */
    public static function resolveAdminConnection(): ?PDO
    {
        return self::resolveConnection('panel');
    }

    /**
     * Resolves a named PDO connection within unified single database (ammonly_dev) or returns null on failure.
     *
     * @param string $target Target tier profile scope ('default', 'panel', 'helpdesk', 'crm', 'shop').
     */
    public static function resolveConnection(string $target = 'default'): ?PDO
    {
        $connection = null;
        try {
            $dbParams = self::resolveConnectionDbParams($target);
            if ($dbParams !== null) {
                $cacheKey = self::buildConnectionCacheKey($target, $dbParams);
                $connection = self::$resolvedConnections[$cacheKey]
                    ??= (new MultiDbRouter([$target => $dbParams]))->getConnection($target);
            }
        } catch (Exception $e) {
            error_log('FallbackPdoResolver connection resolution failed: ' . $e->getMessage());
        }

        return $connection;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function resolveConnectionDbParams(string $target): ?array
    {
        $config = InstallerConfigLoader::load();
        $baseDb = is_array($config['db'] ?? null) ? $config['db'] : [];
        if ($baseDb === []) {
            return null;
        }

        if ($target !== 'default') {
            $dbParams = InstallerConfigLoader::resolveTierDbConfig(AppTier::fromProfile($target), $config);
        } else {
            $dbParams = $baseDb;
            unset($dbParams['tiers'], $dbParams['schema_admin']);
        }

        if (empty($dbParams['dbname'])) {
            $dbParams['dbname'] = self::DEFAULT_DB_NAME;
        }

        return $dbParams;
    }

    /**
     * @param array<string, mixed> $dbParams
     */
    private static function buildConnectionCacheKey(string $target, array $dbParams): string
    {
        $dsn = (string) ($dbParams['dsn'] ?? sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            (string) ($dbParams['host'] ?? '127.0.0.1'),
            (int) ($dbParams['port'] ?? 3306),
            (string) ($dbParams['dbname'] ?? self::DEFAULT_DB_NAME),
            (string) ($dbParams['charset'] ?? 'utf8mb4')
        ));
        $username = (string) ($dbParams['username'] ?? 'root');

        return $target . '|' . $dsn . '|' . $username;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function buildSchemaAdminDbParams(string $explicitUser, ?string $explicitPass): ?array
    {
        $config = InstallerConfigLoader::load();
        $baseDb = is_array($config['db'] ?? null) ? $config['db'] : [];
        $schemaCfg = is_array($baseDb['schema_admin'] ?? null) ? $baseDb['schema_admin'] : [];
        unset($baseDb['tiers'], $baseDb['schema_admin']);

        $credentials = self::resolveSchemaAdminCredentials($explicitUser, $explicitPass, $schemaCfg, $baseDb);
        if ($credentials === null) {
            return null;
        }

        $merged = array_replace($baseDb, $schemaCfg);
        $merged['host'] = self::nonEmptyOrDefault($merged['host'] ?? null, '127.0.0.1');
        $merged['port'] = isset($merged['port']) && (int) $merged['port'] > 0 ? (int) $merged['port'] : 3306;
        $merged['dbname'] = self::nonEmptyOrDefault($merged['dbname'] ?? null, self::DEFAULT_DB_NAME);
        $merged['username'] = $credentials[0];
        $merged['password'] = $credentials[1];
        $merged['charset'] = self::nonEmptyOrDefault($merged['charset'] ?? null, 'utf8mb4');

        return $merged;
    }

    /**
     * @param array<string, mixed> $schemaCfg
     * @param array<string, mixed> $baseDb
     * @return array{0: string, 1: string}|null
     */
    private static function resolveSchemaAdminCredentials(
        string $explicitUser,
        ?string $explicitPass,
        array $schemaCfg,
        array $baseDb
    ): ?array {
        $envUser = self::readEnv(['AMMONLY_DB_ADMIN_USER', 'AMMONLY_DB_SCHEMA_USER']);
        $envPass = self::readEnv(['AMMONLY_DB_ADMIN_PASS', 'AMMONLY_DB_SCHEMA_PASS', 'SQL_PASS_SCHEMA_ADMIN']);
        $cfgUser = trim((string) ($schemaCfg['username'] ?? ''));
        $cfgPass = (string) ($schemaCfg['password'] ?? '');
        $fallbackSecret = match (true) {
            $envPass !== '' => $envPass,
            $cfgPass !== '' => $cfgPass,
            default         => (string) ($baseDb['password'] ?? ''),
        };

        return match (true) {
            $explicitUser !== '' => [$explicitUser, $explicitPass ?? $fallbackSecret],
            $envUser !== '' => [$envUser, $explicitPass ?? $fallbackSecret],
            $explicitPass !== null || $envPass !== '' => [
                $cfgUser !== '' ? $cfgUser : 'usr_schema_admin',
                $explicitPass ?? $envPass,
            ],
            $cfgUser !== '' => [$cfgUser, $cfgPass],
            default => null,
        };
    }

    private static function nonEmptyOrDefault(mixed $value, string $default): string
    {
        $str = trim((string) ($value ?? ''));

        return $str !== '' ? $str : $default;
    }

    /**
     * @param list<string> $keys
     */
    private static function readEnv(array $keys): string
    {
        foreach ($keys as $key) {
            $candidates = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key) ?: null];
            foreach ($candidates as $val) {
                if (is_string($val) && trim($val) !== '') {
                    return trim($val);
                }
            }
        }

        return '';
    }
}
