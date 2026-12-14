<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Adapter\ApcuWithFileFallbackCache;
use App\Core\Database\MultiDbRouter;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Cache\CachedMetadataRepository;
use App\Core\Engine\Infrastructure\Cache\PersistentMetadataCache;
use App\Core\Engine\Infrastructure\Cache\RequestScopedMetadataCache;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Error\CentralErrorHandler;
use App\Core\Installer\Service\WorkspaceExtensionBridge;
use App\Core\Instance\Application\Service\InstanceContextManager;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGateway;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Instance\Infrastructure\Repository\SqlUserInstanceRepository;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\SimpleCache\CacheInterface as SimpleCacheInterface;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Cache\Cache;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Cache\File\FileCache;

/**
 * Bootstraps low-level database connection, cache handlers, error handling, and core metadata repositories.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final class CoreEnvironmentInitializer implements ResettableCacheInterface
{
    private const string LOGS_SUBPATH = '/storage/logs';
    private const int OPCACHE_PROBE_INTERVAL_SECONDS = 5;

    private static int $lastOpcacheResetAt = 0;
    private static int $lastOpcacheProbeAt = 0;

    public static function resetMemoryState(): void
    {
        self::$lastOpcacheResetAt = 0;
        self::$lastOpcacheProbeAt = 0;
    }

    /**
     * Initializes core environment, database, cache, security, metadata and instance managers.
     *
     * @return array{
     *     0: PDO,
     *     1: string,
     *     2: SecurityAndTemplateConfigurator,
     *     3: CacheInterface,
     *     4: mixed,
     *     5: MetadataRepositoryInterface,
     *     6: InstanceContextManager,
     *     7: RemoteInstanceEngineGateway
     * }
     */
    public function initialize(string $basePath, ?PDO $pdo, Psr17Factory $psr17Factory): array
    {
        $this->loadDotEnv($basePath);
        $this->checkAndHandleOpcacheReset($basePath);
        ExtensionClassOverlayAutoloader::register($basePath);
        WorkspaceExtensionBridge::ensureAutoloaded($basePath);
        $rawEnv = trim((string) ($_ENV['APP_ENV'] ?? (getenv('APP_ENV') ?: '')));
        $appEnv = $rawEnv !== '' ? $rawEnv : 'prod';
        if ($appEnv !== 'prod' && $appEnv !== 'production') {
            ModularAutoloadRepairer::repair($basePath);
        }
        CentralErrorHandler::register($basePath . self::LOGS_SUBPATH);

        [$pdo, $prefix] = $this->initializeDatabase($pdo);
        $appDebug = (bool)filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $isUnitTest = ($appEnv === 'test');
        [$cache, $cacheHandler] = $this->initializeCache($basePath, $isUnitTest, $appEnv);

        $sec = new SecurityAndTemplateConfigurator(
            $basePath,
            $pdo,
            $prefix,
            $appEnv,
            $appDebug,
            $psr17Factory,
            $cache
        );

        $tierResolver = new TierPrefixResolver();
        $tierContext = defined('AMMONLY_APP_PROFILE')
            ? (string) AMMONLY_APP_PROFILE
            : (string) ($_SERVER['REQUEST_URI'] ?? '');
        $activeTier = $tierResolver->resolveTier($tierContext);
        $userPrefix = $activeTier->prefix();
        $sqlMetadataRepo = new SqlMetadataRepository($pdo, null, null, null, $userPrefix, $sec->permissionGuard);
        $persistentMetadataCache = new PersistentMetadataCache($sqlMetadataRepo, $cache, 3600);

        $tierPathResolver = new \App\Core\Tier\Application\Service\TierStoragePathResolver();
        $runtimeCacheDir = $tierPathResolver->getRuntimeCachePath($basePath);
        SafeDirectory::ensure($runtimeCacheDir, 0755);
        $compiledCacheFile = $runtimeCacheDir . '/metadata_' . $sec->activeProfile->name . '.php';
        if (!file_exists($compiledCacheFile)) {
            try {
                $compiler = new \App\Core\Engine\Application\Service\MetadataCompilerService(
                    $pdo,
                    $runtimeCacheDir,
                    $userPrefix
                );
                $compiledCacheFile = $compiler->compile($sec->activeProfile->name);
            } catch (\Exception $e) {
                error_log($e->getMessage());
            }
        }
        $cachedMetadataRepo = new CachedMetadataRepository($persistentMetadataCache, $compiledCacheFile);
        $metadataRepo = new RequestScopedMetadataCache($cachedMetadataRepo);

        $userInstanceRepo = new SqlUserInstanceRepository($pdo);
        $instanceContextManager = new InstanceContextManager($userInstanceRepo, $sec->session);
        $remoteApiClient = new \App\Core\Engine\Infrastructure\Client\ClusterTierEngineApiClientAdapter();
        $remoteEngineGateway = new RemoteInstanceEngineGateway($remoteApiClient);

        return [
            $pdo,
            $prefix,
            $sec,
            $cache,
            $cacheHandler,
            $metadataRepo,
            $instanceContextManager,
            $remoteEngineGateway,
        ];
    }

    /**
     * Initializes active database connection and resolves table prefix.
     *
     * @return array{0: PDO, 1: string}
     */
    public function initializeDatabase(?PDO $pdo): array
    {
        $dbConfig = InstallerConfigLoader::load();
        $dbParams = is_array($dbConfig['db'] ?? null) ? $dbConfig['db'] : [];
        $tierContext = defined('AMMONLY_APP_PROFILE')
            ? (string) AMMONLY_APP_PROFILE
            : (string) ($_SERVER['REQUEST_URI'] ?? '');
        $activeTier = (new TierPrefixResolver())->resolveTier($tierContext);
        $tierDbParams = InstallerConfigLoader::resolveTierDbConfig($activeTier, $dbConfig);
        $explicitTier = $tierContext !== ''
            || !$activeTier->isControlPlane()
            || defined('AMMONLY_APP_PROFILE')
            || isset($_SERVER['AMMONLY_APP_PROFILE'])
            || isset($_ENV['AMMONLY_APP_PROFILE'])
            || getenv('AMMONLY_APP_PROFILE') !== false;
        $prefix = $explicitTier
            ? (string) $tierDbParams['table_prefix']
            : (string) ($dbParams['table_prefix'] ?? $dbParams['prefix'] ?? $tierDbParams['table_prefix']);

        // @codeCoverageIgnoreStart
        if ($pdo === null) {
            $connections = [
                'default'          => $tierDbParams,
                $activeTier->value => $tierDbParams,
            ];
            $router = new MultiDbRouter($connections);
            $pdo = $router->getConnectionForTier($activeTier);
        }
        // @codeCoverageIgnoreEnd

        return [$pdo, $prefix];
    }

    /**
     * Initializes PSR-16 cache handler and cache wrapper.
     *
     * @return array{0: \Yiisoft\Cache\CacheInterface, 1: SimpleCacheInterface}
     */
    public function initializeCache(string $basePath, bool $isUnitTest, string $appEnv): array
    {
        $securityStore = $this->createSecurityStore($basePath, $isUnitTest || $appEnv === 'test');
        $tierContext = defined('AMMONLY_APP_PROFILE')
            ? (string) AMMONLY_APP_PROFILE
            : (string) ($_SERVER['REQUEST_URI'] ?? '');
        $activeTier = (new TierPrefixResolver())->resolveTier($tierContext);
        $scopedCache = new \App\Core\Cache\TierScopedCache(new Cache($securityStore), $activeTier);

        return [$scopedCache, $securityStore];
    }

    /**
     * Creates security cache storage handler.
     *
     * @param string $basePath   Application base root directory.
     * @param bool   $isUnitTest Whether running in test mode.
     * @return SimpleCacheInterface PSR-16 cache implementation.
     */
    public function createSecurityStore(string $basePath, bool $isUnitTest): SimpleCacheInterface
    {
        if ($isUnitTest) {
            return new ArrayCache();
        }

        $tierPathResolver = new \App\Core\Tier\Application\Service\TierStoragePathResolver();
        $securityCacheDir = $tierPathResolver->getRuntimeCachePath($basePath) . '/security';
        SafeDirectory::ensure($securityCacheDir, 0750);

        $fileCache = (new FileCache($securityCacheDir))->withDirectoryLevel(2);

        return new ApcuWithFileFallbackCache($fileCache);
    }

    /**
     * Loads environment variables from a .env file located at application root if present.
     */
    public function loadDotEnv(string $basePath): void
    {
        $envPath = $basePath . '/.env';
        if (!file_exists($envPath)) {
            return;
        }

        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                continue;
            }
            [$key, $val] = explode('=', $trimmed, 2);
            $key = trim($key);
            $val = trim($val, " \t\n\r\0\x0B\"'");
            if ($key !== '' && !array_key_exists($key, $_ENV)) {
                $_ENV[$key] = $val;
                putenv("{$key}={$val}");
            }
        }
    }

    private function checkAndHandleOpcacheReset(string $basePath): void
    {
        $now = time();
        if (($now - self::$lastOpcacheProbeAt) < self::OPCACHE_PROBE_INTERVAL_SECONDS) {
            return;
        }
        self::$lastOpcacheProbeAt = $now;

        $resetTimestamp = max(
            $this->readOpcacheResetTimestamp($basePath . '/storage/runtime/.opcache_reset'),
            $this->readOpcacheResetTimestamp($basePath . '/runtime/.opcache_reset')
        );
        if ($resetTimestamp <= 0) {
            return;
        }
        $apcuKey = 'ammonly:opcache_reset_ts:' . hash('xxh3', $basePath);
        $knownResetAt = max(self::$lastOpcacheResetAt, $this->fetchApcuResetTimestamp($apcuKey));

        if ($resetTimestamp <= $knownResetAt) {
            self::$lastOpcacheResetAt = $knownResetAt;
            return;
        }

        self::$lastOpcacheResetAt = $resetTimestamp;
        $this->flushSharedBytecodeAndApcu($apcuKey, $resetTimestamp);
    }

    private function readOpcacheResetTimestamp(string $flag): int
    {
        if (!is_file($flag) || !is_readable($flag)) {
            return 0;
        }
        $rawBytes = file_get_contents($flag);
        $rawContent = is_string($rawBytes) ? trim($rawBytes) : '';
        if (ctype_digit($rawContent) && (int) $rawContent > 0) {
            $parsed = (int) $rawContent;

            return $parsed <= 9_999_999_999 ? $parsed * 1_000_000 : $parsed;
        }

        $mtime = filemtime($flag);

        return ((int) ($mtime !== false ? $mtime : 1)) * 1_000_000;
    }

    private function fetchApcuResetTimestamp(string $apcuKey): int
    {
        if (!$this->isApcuActive()) {
            return 0;
        }

        $success = false;
        $cached = apcu_fetch($apcuKey, $success);

        return $success && is_int($cached) ? $cached : 0;
    }

    private function flushSharedBytecodeAndApcu(string $apcuKey, int $resetTimestamp): void
    {
        $opcacheEnabled = filter_var((string) ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
        $opcacheCliEnabled = PHP_SAPI !== 'cli'
            || filter_var((string) ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOLEAN);
        if (function_exists('opcache_reset') && $opcacheEnabled && $opcacheCliEnabled) {
            opcache_reset();
        }
        if ($this->isApcuActive() && function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
        if ($this->isApcuActive()) {
            apcu_store($apcuKey, $resetTimestamp);
        }
    }

    private function isApcuActive(): bool
    {
        if (!function_exists('apcu_fetch') || !function_exists('apcu_store')) {
            return false;
        }

        return function_exists('apcu_enabled')
            ? apcu_enabled()
            : filter_var((string) ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN);
    }
}
