<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Registry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Core\Bootstrap\Configurator\ModuleDiRegistry;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\UiTypeDefinitionInterface;
use App\Core\Format\Application\Service\UserNumberFormatService;
use Closure;
use LogicException;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionFunction;
use Yiisoft\Validator\ValidatorInterface;

/**
 * Builds the centralized `UiTypeRegistry` containing all 53 built-in UiTypes plus module/extension definitions.
 *
 * Consumes `ModuleDiRegistry` + `ModuleDiKeyAggregator` across early HTTP bootstrap (`ApplicationBootstrap`),
 * `BootstrapEngineFactory`, `DataImportService`, CLI queue workers, and the PSR-11 DI container.
 *
 * @package App\Core\Engine\Application\Registry
 */
final readonly class UiTypeRegistryFactory
{
    public const string DI_DEFINITIONS_KEY = ModuleDiKeyAggregator::UITYPE_DEFS_KEY;

    /**
     * Creates a `UiTypeRegistry` pre-populated with all 53 canonical built-in UiTypes.
     */
    public static function createDefault(
        ?UserNumberFormatService $formatService = null,
        ?PermissionGuard $guard = null,
        ?ValidatorInterface $yiiValidator = null,
    ): UiTypeRegistry {
        return new UiTypeRegistry(
            BuiltInUiTypeDefinitions::createAll($formatService, $guard, $yiiValidator)
        );
    }

    /**
     * Builds a `UiTypeRegistry` with all 53 built-ins plus cached module/extension DI definitions.
     */
    public static function fromBasePath(
        ?string $basePath,
        ?string $activeProfile = null,
        ?UserNumberFormatService $formatService = null,
        ?PermissionGuard $guard = null,
        ?ContainerInterface $container = null,
    ): UiTypeRegistry {
        $registry = self::createDefault($formatService, $guard);
        if ($basePath === null || trim($basePath) === '' || !is_dir($basePath)) {
            return $registry;
        }
        $combined = ModuleDiKeyAggregator::mergeDefinitions(
            ModuleDiRegistry::loadModuleDefinitions($basePath, $activeProfile),
            ModuleDiRegistry::loadExtensionOverrideDefinitions($basePath, $activeProfile),
        );
        if (array_key_exists(self::DI_DEFINITIONS_KEY, $combined)) {
            self::appendResolvedDefinitions($registry, $combined[self::DI_DEFINITIONS_KEY], $container);
        }

        return $registry;
    }

    /**
     * Instantiates and populates a `UiTypeRegistry` from a PSR-11 container.
     */
    public static function fromContainer(ContainerInterface $container): UiTypeRegistry
    {
        $formatService = $container->has(UserNumberFormatService::class)
            ? $container->get(UserNumberFormatService::class) : null;
        $guard = $container->has(PermissionGuard::class)
            ? $container->get(PermissionGuard::class) : null;
        $registry = self::createDefault(
            $formatService instanceof UserNumberFormatService ? $formatService : null,
            $guard instanceof PermissionGuard ? $guard : null
        );
        if ($container->has(self::DI_DEFINITIONS_KEY)) {
            self::appendResolvedDefinitions($registry, $container->get(self::DI_DEFINITIONS_KEY), $container);
        }

        return $registry;
    }

    private static function appendResolvedDefinitions(
        UiTypeRegistry $registry,
        mixed $rawEntry,
        ?ContainerInterface $container = null,
    ): void {
        if ($rawEntry === null) {
            return;
        }
        $resolved = is_callable($rawEntry) ? self::invokeFactory($rawEntry, $container) : $rawEntry;
        if (!is_iterable($resolved)) {
            return;
        }
        foreach ($resolved as $item) {
            $def = self::resolveSingleDefinition($item, $container);
            if ($def instanceof UiTypeDefinitionInterface) {
                $registry->register($def, true);
            }
        }
    }

    private static function resolveSingleDefinition(
        mixed $item,
        ?ContainerInterface $container,
    ): ?UiTypeDefinitionInterface {
        $built = $item;
        if (is_callable($item)) {
            $built = self::invokeFactory($item, $container);
        } elseif (is_string($item) && class_exists($item)) {
            if ($container !== null && $container->has($item)) {
                $built = $container->get($item);
            } else {
                $ctor = (new ReflectionClass($item))->getConstructor();
                if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
                    error_log(sprintf("[UiTypeRegistryFactory] Skipping '%s': requires DI container.", $item));
                    return null;
                }
                $built = new $item();
            }
        }

        return $built instanceof UiTypeDefinitionInterface ? $built : null;
    }

    private static function invokeFactory(callable $factory, ?ContainerInterface $container): mixed
    {
        if ($container !== null) {
            return $factory($container);
        }
        $needsContainer = $factory instanceof Closure
            && (new ReflectionFunction($factory))->getNumberOfRequiredParameters() > 0;
        if (!$needsContainer) {
            return $factory();
        }
        $result = [];
        try {
            $result = $factory(self::createEmptyContainer());
        } catch (NotFoundExceptionInterface $e) {
            error_log('[UiTypeRegistryFactory] Skipping UiType factory requiring container: ' . $e->getMessage());
        }

        return $result;
    }

    private static function createEmptyContainer(): ContainerInterface
    {
        return new readonly class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new class ("Service '{$id}' is unavailable.") extends LogicException
                    implements NotFoundExceptionInterface {
                };
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
    }
}
