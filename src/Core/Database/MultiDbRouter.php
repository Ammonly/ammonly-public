<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Exception\DatabaseConnectionException;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Mysql\Connection as MysqlConnection;
use Yiisoft\Db\Mysql\Driver as MysqlDriver;

/**
 * Multi-Database PDO and Yii3 Connection Router.
 *
 * Manages multiple database connection instances (default, tenant, replica) dynamically.
 *
 * @package App\Core\Database
 */
final class MultiDbRouter
{
    public const int DEFAULT_WEB_STATEMENT_TIMEOUT_SECONDS = 5;

    /**
     * Active PDO connection instances cache.
     *
     * @var array<string, PDO>
     */
    private array $connections = [];

    /**
     * Active Yii3 database connection instances cache.
     *
     * @var array<string, ConnectionInterface>
     */
    private array $yiiConnections = [];

    /**
     * MultiDbRouter constructor.
     *
     * @param array<string, array<string, mixed>> $configs Connection configurations array indexed by name.
     * @param bool|null $isCliRuntime Optional SAPI CLI override for deterministic testing.
     */
    public function __construct(
        private readonly array $configs = [],
        private readonly ?bool $isCliRuntime = null
    ) {
    }

    /**
     * Obtains or creates a PDO connection by name.
     *
     * @param string $name Connection name (e.g. 'default').
     * @return PDO Initialized PDO instance.
     * @throws DatabaseConnectionException If connection config is missing or invalid.
     */
    public function getConnection(string $name = 'default'): PDO
    {
        if (isset($this->connections[$name])) {
            return $this->connections[$name];
        }

        if (!isset($this->configs[$name])) {
            throw new DatabaseConnectionException("Database connection configuration not found for key: '{$name}'");
        }

        $config = $this->configs[$name];
        $dsn = (string)($config['dsn'] ?? sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config['host'] ?? '127.0.0.1',
            $config['port'] ?? 3306,
            $config['dbname'] ?? 'ammonly_dev',
            $config['charset'] ?? 'utf8mb4'
        ));

        $options = $this->buildPdoOptions($dsn, $config);

        $pdo = new PDO(
            $dsn,
            (string)($config['username'] ?? 'root'),
            (string)($config['password'] ?? ''),
            $options
        );

        if (str_starts_with($dsn, 'mysql:')) {
            $timeoutSeconds = $this->resolveStatementTimeoutSeconds($name, $config);
            if ($timeoutSeconds > 0) {
                try {
                    $version = strtolower((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
                    $timeoutSql = $this->buildStatementTimeoutSql(str_contains($version, 'mariadb'), $timeoutSeconds);
                    if ($timeoutSql !== null) {
                        $pdo->exec($timeoutSql);
                    }
                } catch (\PDOException $e) {
                    error_log($e->getMessage());
                }
            }
        }

        $this->connections[$name] = $pdo;
        return $pdo;
    }

    /**
     * Obtains or creates a PDO connection for a specific application tier.
     *
     * @param AppTier $tier Target application tier.
     * @return PDO Initialized PDO instance for the tier, or default connection.
     * @throws DatabaseConnectionException If neither tier nor default connection config is valid.
     */
    public function getConnectionForTier(AppTier $tier): PDO
    {
        $tierKey = $tier->value;
        if (isset($this->connections[$tierKey]) || isset($this->configs[$tierKey])) {
            return $this->getConnection($tierKey);
        }

        return $this->getConnection('default');
    }

    /**
     * Checks whether a named connection or configuration is registered.
     *
     * @param string $name Connection configuration name.
     * @return bool True if registered.
     */
    public function hasConnection(string $name): bool
    {
        return isset($this->connections[$name]) || isset($this->configs[$name]);
    }

    /**
     * Resolves per-connection statement timeout in seconds (`0` disables the session timeout).
     *
     * @param array<string, mixed> $config
     */
    public function resolveStatementTimeoutSeconds(string $name, array $config = []): int
    {
        $explicit = $config['statement_timeout_seconds'] ?? $config['statement_timeout'] ?? null;
        if (is_int($explicit) || is_float($explicit) || (is_string($explicit) && is_numeric(trim($explicit)))) {
            return max(0, (int) $explicit);
        }

        $isCli = $this->isCliRuntime ?? (PHP_SAPI === 'cli');
        if ($name === 'schema_admin' || $isCli) {
            return 0;
        }

        return self::DEFAULT_WEB_STATEMENT_TIMEOUT_SECONDS;
    }

    public function buildStatementTimeoutSql(bool $isMariaDb, int $timeoutSeconds): ?string
    {
        if ($timeoutSeconds <= 0) {
            return null;
        }

        return $isMariaDb
            ? sprintf('SET SESSION max_statement_time = %d', $timeoutSeconds)
            : sprintf('SET SESSION max_execution_time = %d', $timeoutSeconds * 1000);
    }

    /**
     * Builds secure PDO connection options based on DSN driver and config.
     *
     * @param string $dsn Target connection DSN.
     * @param array<string, mixed> $config Connection configuration.
     * @return array<int, mixed> PDO options array.
     */
    public function buildPdoOptions(string $dsn, array $config = []): array
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        if (!empty($config['persistent'])) {
            $options[PDO::ATTR_PERSISTENT] = true;
        }
        if (str_starts_with($dsn, 'mysql:')) {
            $initAttr = class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND;
            $multiAttr = class_exists(\Pdo\Mysql::class)
                ? \Pdo\Mysql::ATTR_MULTI_STATEMENTS
                : PDO::MYSQL_ATTR_MULTI_STATEMENTS;
            $options[$initAttr] = 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, '
                . 'SESSION group_concat_max_len = 1048576';
            $options[$multiAttr] = false;
        }

        return $options;
    }

    /**
     * Obtains or creates a Yii3 database connection instance by name.
     *
     * @param string $name Connection configuration name (e.g. 'default').
     * @return ConnectionInterface Initialized Yii3 database connection.
     * @throws DatabaseConnectionException If connection config is missing.
     */
    public function getYiiConnection(string $name = 'default'): ConnectionInterface
    {
        if (isset($this->yiiConnections[$name])) {
            return $this->yiiConnections[$name];
        }

        if (!isset($this->configs[$name])) {
            throw new DatabaseConnectionException("Database connection configuration not found for key: '{$name}'");
        }

        $config = $this->configs[$name];
        $dsn = (string)($config['dsn'] ?? sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config['host'] ?? '127.0.0.1',
            $config['port'] ?? 3306,
            $config['dbname'] ?? 'ammonly_dev',
            $config['charset'] ?? 'utf8mb4'
        ));

        $driver = new MysqlDriver(
            $dsn,
            (string)($config['username'] ?? 'root'),
            (string)($config['password'] ?? ''),
            $this->buildPdoOptions($dsn, $config)
        );

        $schemaCache = new SchemaCache(new ArrayCache());
        $connection = new MysqlConnection($driver, $schemaCache);
        $this->yiiConnections[$name] = $connection;

        return $connection;
    }
}
