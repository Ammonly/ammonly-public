<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Registry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Core\Bootstrap\Configurator\ModuleDiRegistry;
use App\Core\Engine\Application\FieldMechanism\BuiltInFieldMechanismsCatalog;
use App\Core\Engine\Domain\Contract\DuplicateMatcherInterface;
use App\Core\Engine\Domain\Contract\FieldUiWidgetDefinitionInterface;
use App\Core\Engine\Domain\Contract\PatternFunctionInterface;
use Psr\Container\ContainerInterface;
use ReflectionClass;

/**
 * Assembles `FieldMechanismRegistry` with all built-in 3-Axis mechanisms plus module and extension
 * DI contributions aggregated under `ModuleDiKeyAggregator` (`engine.field_*`).
 *
 * @package App\Core\Engine\Application\Registry
 */
final readonly class FieldMechanismRegistryFactory
{
    public static function createDefault(): FieldMechanismRegistry
    {
        return new FieldMechanismRegistry(
            BuiltInFieldMechanismsCatalog::createPatternFunctions(),
            BuiltInFieldMechanismsCatalog::createUiWidgets(),
            BuiltInFieldMechanismsCatalog::createDuplicateMatchers(),
        );
    }

    public static function fromBasePath(
        ?string $basePath,
        ?string $activeProfile = null,
        ?ContainerInterface $container = null,
    ): FieldMechanismRegistry {
        $registry = self::createDefault();
        if ($basePath === null || trim($basePath) === '' || !is_dir($basePath)) {
            return $registry;
        }
        $combined = ModuleDiKeyAggregator::mergeDefinitions(
            ModuleDiRegistry::loadModuleDefinitions($basePath, $activeProfile),
            ModuleDiRegistry::loadExtensionOverrideDefinitions($basePath, $activeProfile),
        );

        foreach ([
            ModuleDiKeyAggregator::FIELD_PATTERN_FUNCTIONS_KEY,
            ModuleDiKeyAggregator::FIELD_UI_WIDGETS_KEY,
            ModuleDiKeyAggregator::FIELD_DUPLICATE_MATCHERS_KEY,
        ] as $key) {
            self::appendEntries($registry, $combined[$key] ?? null, $container);
        }

        return $registry;
    }

    public static function fromContainer(ContainerInterface $container): FieldMechanismRegistry
    {
        $registry = self::createDefault();
        foreach ([
            ModuleDiKeyAggregator::FIELD_PATTERN_FUNCTIONS_KEY,
            ModuleDiKeyAggregator::FIELD_UI_WIDGETS_KEY,
            ModuleDiKeyAggregator::FIELD_DUPLICATE_MATCHERS_KEY,
        ] as $key) {
            if ($container->has($key)) {
                self::appendEntries($registry, $container->get($key), $container);
            }
        }

        return $registry;
    }

    private static function appendEntries(
        FieldMechanismRegistry $registry,
        mixed $rawEntry,
        ?ContainerInterface $container,
    ): void {
        if ($rawEntry === null) {
            return;
        }
        $resolved = self::invokeIfCallable($rawEntry, $container);
        if (!is_iterable($resolved)) {
            return;
        }

        foreach ($resolved as $item) {
            $instance = self::instantiateItem($item, $container);
            if ($instance instanceof PatternFunctionInterface) {
                $registry->registerPatternFunction($instance, true);
            } elseif ($instance instanceof FieldUiWidgetDefinitionInterface) {
                $registry->registerUiWidget($instance, true);
            } elseif ($instance instanceof DuplicateMatcherInterface) {
                $registry->registerDuplicateMatcher($instance, true);
            }
        }
    }

    private static function invokeIfCallable(mixed $value, ?ContainerInterface $container): mixed
    {
        if (!is_callable($value)) {
            return $value;
        }

        return $container !== null ? $value($container) : $value();
    }

    private static function instantiateItem(mixed $item, ?ContainerInterface $container): mixed
    {
        $unwrapped = self::invokeIfCallable($item, $container);
        if (!is_string($unwrapped) || !class_exists($unwrapped)) {
            return $unwrapped;
        }
        if ($container !== null && $container->has($unwrapped)) {
            return $container->get($unwrapped);
        }
        $ctor = (new ReflectionClass($unwrapped))->getConstructor();

        return ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0)
            ? null
            : new $unwrapped();
    }
}
