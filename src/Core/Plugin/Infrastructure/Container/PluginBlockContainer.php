<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Plugin\Infrastructure\Container;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiRegistry;
use App\Core\Layout\Domain\Contract\BlockInterface;
use Closure;
use Exception;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Tier-aware PSR-11 container bridging `ModuleDiRegistry` definitions (`src/Modules`, `src/Plugins`,
 * and `extensions/<slug>/Config/di.php`) with runtime shell/storefront services for `BlockInterface` resolution.
 */
final class PluginBlockContainer implements ContainerInterface
{
    /** @var array<string, mixed> */
    private array $definitions;

    /** @var array<string, object> */
    private array $instances = [];

    /** @var array<string, true> */
    private array $resolving = [];

    /**
     * @param array<string, mixed> $definitions
     */
    public function __construct(array $definitions = [])
    {
        $this->definitions = $definitions;
    }

    /**
     * Builds a tier-scoped container merging `ModuleDiRegistry` core + extension DI bindings and `$runtimeServices`.
     *
     * @param array<string, mixed> $runtimeServices
     */
    public static function forTier(
        string $basePath,
        ?string $activeProfile,
        array $runtimeServices = [],
    ): self {
        $coreDefs = $basePath !== '' && is_dir($basePath)
            ? ModuleDiRegistry::loadModuleDefinitions($basePath, $activeProfile)
            : [];
        $extDefs = $basePath !== '' && is_dir($basePath)
            ? ModuleDiRegistry::loadExtensionOverrideDefinitions($basePath, $activeProfile)
            : [];

        return new self(array_replace($coreDefs, $extDefs, $runtimeServices));
    }

    public function has(string $id): bool
    {
        if (isset($this->instances[$id]) || array_key_exists($id, $this->definitions)) {
            return true;
        }

        return $this->canAutowireBlock($id);
    }

    public function get(string $id): mixed
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }
        if (isset($this->resolving[$id])) {
            throw $this->notFound("Circular dependency detected while resolving '{$id}'.");
        }

        $this->resolving[$id] = true;
        try {
            $resolved = $this->resolveEntry($id);
            if (is_object($resolved)) {
                $this->instances[$id] = $resolved;
            }

            return $resolved;
        } finally {
            unset($this->resolving[$id]);
        }
    }

    private function resolveEntry(string $id): mixed
    {
        if (array_key_exists($id, $this->definitions)) {
            return $this->evaluateDefinition($id, $this->definitions[$id]);
        }
        if ($this->canAutowireBlock($id)) {
            return $this->autowireClass($id);
        }

        throw $this->notFound("Service or plugin block not found: {$id}");
    }

    private function evaluateDefinition(string $id, mixed $def): mixed
    {
        if ($def instanceof Closure) {
            $ref = new ReflectionFunction($def);

            return $ref->getNumberOfParameters() > 0 ? $def($this) : $def();
        }
        if (is_string($def) && $def !== $id && ($this->has($def) || class_exists($def))) {
            return (array_key_exists($def, $this->definitions) || isset($this->instances[$def]))
                ? $this->get($def)
                : $this->autowireClass($def);
        }

        return $def;
    }

    private function canAutowireBlock(string $id): bool
    {
        if (!class_exists($id) || !is_subclass_of($id, BlockInterface::class)) {
            return false;
        }
        $ref = new ReflectionClass($id);
        if (!$ref->isInstantiable()) {
            return false;
        }
        $ctor = $ref->getConstructor();

        return $ctor === null || $this->canSatisfyConstructor($ctor);
    }

    private function canSatisfyConstructor(ReflectionMethod $ctor): bool
    {
        foreach ($ctor->getParameters() as $param) {
            $type = $param->getType();
            $typeName = ($type instanceof ReflectionNamedType && !$type->isBuiltin()) ? $type->getName() : '';
            $canInject = $typeName !== ''
                && !isset($this->resolving[$typeName])
                && (isset($this->instances[$typeName])
                    || array_key_exists($typeName, $this->definitions)
                    || $this->canAutowireDependency($typeName));
            if (!$canInject && !$param->isDefaultValueAvailable() && !$param->allowsNull()) {
                return false;
            }
        }

        return true;
    }

    private function canAutowireDependency(string $className): bool
    {
        if (!class_exists($className)) {
            return false;
        }
        $ref = new ReflectionClass($className);
        if (!$ref->isInstantiable()) {
            return false;
        }
        $ctor = $ref->getConstructor();

        return $ctor === null || $ctor->getNumberOfRequiredParameters() === 0 || $this->canSatisfyConstructor($ctor);
    }

    private function autowireClass(string $className): object
    {
        $ref = new ReflectionClass($className);
        if (!$ref->isInstantiable()) {
            throw $this->notFound("Class '{$className}' is not instantiable.");
        }
        $ctor = $ref->getConstructor();
        if ($ctor === null || $ctor->getNumberOfParameters() === 0) {
            return $ref->newInstance();
        }

        $args = [];
        foreach ($ctor->getParameters() as $param) {
            $args[] = $this->resolveConstructorArg($param, $className);
        }

        return $ref->newInstanceArgs($args);
    }

    private function resolveConstructorArg(\ReflectionParameter $param, string $ownerClass): mixed
    {
        $typed = $this->tryResolveTypedDependency($param);
        if ($typed !== null) {
            return $typed;
        }
        if ($param->isDefaultValueAvailable() || $param->allowsNull()) {
            return $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null;
        }

        throw $this->notFound("Unable to resolve parameter '\${$param->getName()}' for '{$ownerClass}'.");
    }

    private function tryResolveTypedDependency(\ReflectionParameter $param): ?object
    {
        $type = $param->getType();
        $typeName = ($type instanceof ReflectionNamedType && !$type->isBuiltin()) ? $type->getName() : '';
        if ($typeName === '') {
            return null;
        }
        $resolved = null;
        if (isset($this->instances[$typeName]) || array_key_exists($typeName, $this->definitions)) {
            $svc = $this->get($typeName);
            $resolved = is_object($svc) ? $svc : null;
        } elseif ($this->canAutowireDependency($typeName)) {
            $resolved = $this->instances[$typeName] = $this->autowireClass($typeName);
        }

        return $resolved;
    }

    private function notFound(string $message): NotFoundExceptionInterface
    {
        return new class($message) extends InvalidArgumentException implements NotFoundExceptionInterface {};
    }
}
