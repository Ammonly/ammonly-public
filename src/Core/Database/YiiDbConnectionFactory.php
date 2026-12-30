<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;
use Psr\SimpleCache\CacheInterface as SimpleCacheInterface;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Constraint\ForeignKey;
use Yiisoft\Db\Expression\Value\UuidValue;
use Yiisoft\Db\Helper\DbUuidHelper;
use Yiisoft\Db\Mysql\Connection;
use Yiisoft\Db\Mysql\Driver;

/**
 * Factory creating configured Yii3 DB (`Yiisoft\Db\Connection\ConnectionInterface`) instances.
 *
 * Bridges Ammonly installer database configuration and tier table prefixes with
 * `Yiisoft\Db\Mysql\Connection`, `Yiisoft\Db\Mysql\Driver`, and `Yiisoft\Db\Cache\SchemaCache`.
 *
 * @package App\Core\Database
 */
final readonly class YiiDbConnectionFactory
{
    /**
     * Creates a `Yiisoft\Db\Connection\ConnectionInterface` from configuration parameters.
     *
     * @param array<string, mixed>      $dbParams    Optional explicit database parameters.
     * @param SimpleCacheInterface|null $psrCache    Optional PSR-16 cache for schema caching.
     * @param string|null               $tablePrefix Optional table prefix (e.g. `t1_`, `t2_`, `t3_`).
     */
    public static function create(
        array $dbParams = [],
        ?SimpleCacheInterface $psrCache = null,
        ?string $tablePrefix = null
    ): ConnectionInterface {
        if ($dbParams === []) {
            $config = InstallerConfigLoader::load();
            $loaded = $config['db'] ?? [];
            $dbParams = is_array($loaded) ? $loaded : [];
        }

        $dsn = self::buildDsn($dbParams);
        $username = (string) ($dbParams['user'] ?? $dbParams['username'] ?? '');
        $password = (string) ($dbParams['password'] ?? $dbParams['pass'] ?? '');
        $charset = (string) ($dbParams['charset'] ?? 'utf8mb4');

        $pdoOptions = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        if (str_starts_with($dsn, 'mysql:')) {
            $safeCharset = $charset === 'utf8' ? 'utf8' : 'utf8mb4';
            $hasMysqlClass = class_exists(\Pdo\Mysql::class);
            $initAttr = $hasMysqlClass ? \Pdo\Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND;
            $multiAttr = $hasMysqlClass ? \Pdo\Mysql::ATTR_MULTI_STATEMENTS : PDO::MYSQL_ATTR_MULTI_STATEMENTS;
            $pdoOptions[$initAttr] = sprintf(
                'SET NAMES %s COLLATE %s_unicode_ci, SESSION group_concat_max_len = 1048576',
                $safeCharset,
                $safeCharset
            );
            $pdoOptions[$multiAttr] = false;
        }

        $driver = new Driver($dsn, $username, $password, $pdoOptions);
        $driver->charset($charset);

        $connection = new Connection($driver, new SchemaCache($psrCache));

        $resolvedPrefix = $tablePrefix ?? (
            isset($dbParams['table_prefix']) && is_string($dbParams['table_prefix'])
                ? $dbParams['table_prefix']
                : null
        );
        if ($resolvedPrefix !== null && $resolvedPrefix !== '') {
            $connection->setTablePrefix($resolvedPrefix);
        }

        return $connection;
    }

    /**
     * Builds a PDO DSN string from database configuration array.
     *
     * @param array<string, mixed> $dbParams
     */
    public static function buildDsn(array $dbParams): string
    {
        if (isset($dbParams['dsn']) && is_string($dbParams['dsn']) && $dbParams['dsn'] !== '') {
            return $dbParams['dsn'];
        }

        $host = (string) ($dbParams['host'] ?? '127.0.0.1');
        $port = (int) ($dbParams['port'] ?? 3306);
        $dbname = (string) ($dbParams['dbname'] ?? $dbParams['database'] ?? 'ammonly_dev');
        $charset = (string) ($dbParams['charset'] ?? 'utf8mb4');

        return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $dbname, $charset);
    }

    /**
     * Creates a DBMS-agnostic `UuidValue` expression bound as 16 raw bytes (`BINARY(16)` / `LOB`) on MySQL & MariaDB.
     *
     * Accepts canonical 36-char UUIDs, 32-char hex strings, or 16 raw bytes.
     */
    public static function uuidValue(string $uuid): UuidValue
    {
        return new UuidValue($uuid);
    }

    /**
     * Converts a 16-byte `BINARY(16)` value (or 32/36-char UUID representation) into canonical lowercase UUID string.
     */
    public static function binaryToUuid(string $bytes): string
    {
        return DbUuidHelper::toUuid($bytes);
    }

    /**
     * Loads foreign key constraints for a validated table name via Yii3 schema introspection
     * (compatible with `PDO::ATTR_EMULATE_PREPARES => false` in `yiisoft/db-mysql` 2.1+).
     *
     * @return array<string, ForeignKey>
     */
    public static function loadTableForeignKeys(ConnectionInterface $connection, string $tableName): array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table');

        return $connection->getSchema()->getTableForeignKeys($safeTable);
    }
}
