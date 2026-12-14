<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Yiisoft\Cache\Cache;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Cache\File\FileCache;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * CoreServiceProvider.
 *
 * Registers foundational PSR-17 factories, cache interfaces, and cryptographic services.
 *
 * @package App\Core\Bootstrap\Provider
 */
final class CoreServiceProvider implements ServiceProviderInterface
{
    /**
     * @return array<string, mixed> Definitions mapping for PSR-11 container.
     */
    public function getDefinitions(): array
    {
        return [
            Psr17Factory::class                  => static fn(): Psr17Factory => new Psr17Factory(),
            ResponseFactoryInterface::class      => static fn(Psr17Factory $f): ResponseFactoryInterface => $f,
            ServerRequestFactoryInterface::class => static fn(Psr17Factory $f): ServerRequestFactoryInterface => $f,
            StreamFactoryInterface::class        => static fn(Psr17Factory $f): StreamFactoryInterface => $f,
            UriFactoryInterface::class           => static fn(Psr17Factory $f): UriFactoryInterface => $f,

            EncryptionServiceInterface::class    => static fn(): EncryptionServiceInterface => (
                new AesGcmEncryptionService()
            ),
            AesGcmEncryptionService::class       => static fn(): AesGcmEncryptionService => (
                new AesGcmEncryptionService()
            ),

            \Yiisoft\Hydrator\HydratorInterface::class => static fn(): \Yiisoft\Hydrator\HydratorInterface => (
                new \Yiisoft\Hydrator\Hydrator()
            ),
            \Yiisoft\Hydrator\Hydrator::class          => static fn(): \Yiisoft\Hydrator\Hydrator => (
                new \Yiisoft\Hydrator\Hydrator()
            ),

            \Yiisoft\Validator\ValidatorInterface::class => static fn(): \Yiisoft\Validator\ValidatorInterface => (
                new \Yiisoft\Validator\Validator()
            ),
            \Yiisoft\Validator\Validator::class          => static fn(): \Yiisoft\Validator\Validator => (
                new \Yiisoft\Validator\Validator()
            ),

            \Yiisoft\DataResponse\DataResponseFactoryInterface::class => static fn(
                Psr17Factory $f
            ): \Yiisoft\DataResponse\DataResponseFactoryInterface => (
                new \Yiisoft\DataResponse\DataResponseFactory($f, $f)
            ),
            \Yiisoft\DataResponse\DataResponseFactory::class          => static fn(
                Psr17Factory $f
            ): \Yiisoft\DataResponse\DataResponseFactory => (
                new \Yiisoft\DataResponse\DataResponseFactory($f, $f)
            ),

            \App\Core\Asset\AssetManagerInterface::class => static fn(): \App\Core\Asset\AssetManagerInterface => (
                new \App\Core\Asset\YiiAssetManager(dirname(__DIR__, 4) . '/public')
            ),

            \Yiisoft\Router\UrlMatcherInterface::class => static fn(): \Yiisoft\Router\UrlMatcherInterface => (
                \App\Core\Router\AppRouterFactory::createMatcher()
            ),

            \Yiisoft\Assets\AssetManager::class => static function (): \Yiisoft\Assets\AssetManager {
                $aliases = new \Yiisoft\Aliases\Aliases(['@root' => dirname(__DIR__, 4) . '/public']);
                $loader = new \Yiisoft\Assets\AssetLoader($aliases);
                return new \Yiisoft\Assets\AssetManager($aliases, $loader);
            },

            CacheInterface::class                => static function (): CacheInterface {
                $resolver = new \App\Core\Tier\Application\Service\TierStoragePathResolver();
                $activeTier = $resolver->resolveTier();
                $cacheDir = $resolver->getRuntimeCachePath(dirname(__DIR__, 4), $activeTier);
                \App\Shared\Infrastructure\Filesystem\SafeDirectory::ensure($cacheDir, 0755);
                $fileCache = (new FileCache($cacheDir))->withDirectoryLevel(0);
                $l1Cache = new \App\Core\Cache\Adapter\ApcuWithFileFallbackCache(
                    $fileCache,
                    'ammonly:app:' . $activeTier->value . ':'
                );
                return new \App\Core\Cache\TierScopedCache(new Cache($l1Cache), $activeTier);
            },
            \Psr\SimpleCache\CacheInterface::class => static fn(
                CacheInterface $c
            ): \Psr\SimpleCache\CacheInterface => $c->psr(),

            \App\Shared\Infrastructure\Validation\RequestValidationService::class => static fn(
                \Yiisoft\Hydrator\HydratorInterface $h,
                \Yiisoft\Validator\ValidatorInterface $v,
                \Yiisoft\Strings\Inflector $inflector
            ): \App\Shared\Infrastructure\Validation\RequestValidationService => (
                new \App\Shared\Infrastructure\Validation\RequestValidationService($h, $v, $inflector)
            ),

            \Yiisoft\Strings\Inflector::class => static fn(): \Yiisoft\Strings\Inflector => (
                new \Yiisoft\Strings\Inflector()
            ),

            \Yiisoft\Hydrator\Validator\Attribute\ValidateResolver::class => static fn(
                \Yiisoft\Validator\ValidatorInterface $v
            ): \Yiisoft\Hydrator\Validator\Attribute\ValidateResolver => (
                new \Yiisoft\Hydrator\Validator\Attribute\ValidateResolver($v)
            ),

            \Yiisoft\Hydrator\Validator\ValidatingHydrator::class => static fn(
                \Yiisoft\Hydrator\HydratorInterface $h,
                \Yiisoft\Validator\ValidatorInterface $v,
                \Yiisoft\Hydrator\Validator\Attribute\ValidateResolver $r
            ): \Yiisoft\Hydrator\Validator\ValidatingHydrator => (
                new \Yiisoft\Hydrator\Validator\ValidatingHydrator($h, $v, $r)
            ),

            \Yiisoft\ResponseDownload\DownloadResponseFactory::class => static fn(
                Psr17Factory $f
            ): \Yiisoft\ResponseDownload\DownloadResponseFactory => (
                new \Yiisoft\ResponseDownload\DownloadResponseFactory($f, $f)
            ),

            \App\Core\Http\Application\Service\FileDownloadService::class => static fn(
                \Yiisoft\ResponseDownload\DownloadResponseFactory $df
            ): \App\Core\Http\Application\Service\FileDownloadService => (
                new \App\Core\Http\Application\Service\FileDownloadService($df)
            ),

            \Yiisoft\Mutex\MutexFactoryInterface::class => static function (
                \Psr\Container\ContainerInterface $c
            ): \Yiisoft\Mutex\MutexFactoryInterface {
                if ($c->has(\PDO::class)) {
                    $pdo = $c->get(\PDO::class);
                    if ($pdo instanceof \PDO && $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
                        return new \Yiisoft\Mutex\Mysql\MysqlMutexFactory($pdo);
                    }
                }
                $lockDir = dirname(__DIR__, 4) . '/storage/runtime/locks';
                \App\Shared\Infrastructure\Filesystem\SafeDirectory::ensure($lockDir, 0775);
                return new \Yiisoft\Mutex\File\FileMutexFactory($lockDir);
            },

            \Yiisoft\Mutex\Synchronizer::class => static fn(
                \Yiisoft\Mutex\MutexFactoryInterface $mf
            ): \Yiisoft\Mutex\Synchronizer => new \Yiisoft\Mutex\Synchronizer($mf),

            \App\Core\Concurrency\Application\Service\DistributedLockService::class => static fn(
                \Yiisoft\Mutex\MutexFactoryInterface $mf
            ): \App\Core\Concurrency\Application\Service\DistributedLockService => (
                new \App\Core\Concurrency\Application\Service\DistributedLockService($mf)
            ),

            \Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver::class => static fn(
            ): \Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver => (
                new \Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver()
            ),

            \App\Core\Security\Middleware\TrustedProxyMiddleware::class => static fn(
            ): \App\Core\Security\Middleware\TrustedProxyMiddleware => (
                \App\Core\Security\Middleware\TrustedProxyMiddleware::fromEnvironment()
            ),
        ];
    }

    /**
     * @return array<string, mixed> Service extensions mapping.
     */
    public function getExtensions(): array
    {
        return [];
    }
}
