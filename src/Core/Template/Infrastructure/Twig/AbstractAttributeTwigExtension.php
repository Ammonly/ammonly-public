<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Infrastructure\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment as TwigEnvironment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Base Twig extension discovering `#[AsTwigFunction]` and `#[AsTwigFilter]` attributes on `$this`.
 *
 * Compatible both with direct `$twig->addExtension(new ConcreteExtension(...))` registration (including
 * `GlobalsInterface` subclasses and standalone test environments) and with lazy zero-instantiation
 * `LazyTwigRuntimeLoader::registerLazyExtension($twig, ConcreteExtension::class, fn() => ...)` wiring.
 */
abstract class AbstractAttributeTwigExtension extends AbstractExtension
{
    /** @var list<TwigFilter>|null */
    private ?array $resolvedFilters = null;

    /** @var list<TwigFunction>|null */
    private ?array $resolvedFunctions = null;

    /** @return list<TwigFilter> */
    final public function getFilters(): array
    {
        if ($this->resolvedFilters === null) {
            $this->discoverAttributes();
        }

        return $this->resolvedFilters ?? [];
    }

    /** @return list<TwigFunction> */
    final public function getFunctions(): array
    {
        if ($this->resolvedFunctions === null) {
            $this->discoverAttributes();
        }

        return $this->resolvedFunctions ?? [];
    }

    private function discoverAttributes(): void
    {
        $filters = [];
        $functions = [];
        $reflection = new ReflectionClass(static::class);

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $callable = $method->isStatic()
                ? [static::class, $method->getName()]
                : [$this, $method->getName()];
            $needsEnv = $this->methodAcceptsEnvironmentFirst($method);

            foreach ($method->getAttributes(AsTwigFilter::class) as $attrRef) {
                /** @var AsTwigFilter $attr */
                $attr = $attrRef->newInstance();
                $filters[$attr->name] = new TwigFilter($attr->name, $callable, [
                    'needs_context'             => $attr->needsContext ?? false,
                    'needs_environment'         => $attr->needsEnvironment ?? $needsEnv,
                    'needs_charset'             => $attr->needsCharset ?? false,
                    'needs_is_sandboxed'        => $attr->needsIsSandboxed ?? false,
                    'is_variadic'               => $method->isVariadic(),
                    'is_safe'                   => $attr->isSafe,
                    'is_safe_callback'          => $attr->isSafeCallback,
                    'pre_escape'                => $attr->preEscape,
                    'preserves_safety'          => $attr->preservesSafety,
                    'always_allowed_in_sandbox' => $attr->alwaysAllowedInSandbox ?? false,
                    'deprecation_info'          => $attr->deprecationInfo,
                ]);
            }

            foreach ($method->getAttributes(AsTwigFunction::class) as $attrRef) {
                /** @var AsTwigFunction $attr */
                $attr = $attrRef->newInstance();
                $functions[$attr->name] = new TwigFunction($attr->name, $callable, [
                    'needs_context'             => $attr->needsContext ?? false,
                    'needs_environment'         => $attr->needsEnvironment ?? $needsEnv,
                    'needs_charset'             => $attr->needsCharset ?? false,
                    'needs_is_sandboxed'        => $attr->needsIsSandboxed ?? false,
                    'is_variadic'               => $method->isVariadic(),
                    'is_safe'                   => $attr->isSafe,
                    'is_safe_callback'          => $attr->isSafeCallback,
                    'always_allowed_in_sandbox' => $attr->alwaysAllowedInSandbox ?? false,
                    'deprecation_info'          => $attr->deprecationInfo,
                ]);
            }
        }

        $this->resolvedFilters = array_values($filters);
        $this->resolvedFunctions = array_values($functions);
    }

    private function methodAcceptsEnvironmentFirst(ReflectionMethod $method): bool
    {
        $params = $method->getParameters();
        if ($params === []) {
            return false;
        }
        $type = $params[0]->getType();

        return $type instanceof ReflectionNamedType
            && $type->getName() === TwigEnvironment::class
            && !$params[0]->isVariadic();
    }
}
