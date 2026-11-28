<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Infrastructure\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;
use Twig\Environment as TwigEnvironment;
use Twig\Extension\AttributeExtension;
use Twig\RuntimeLoader\RuntimeLoaderInterface;
use WeakMap;

/**
 * Per-environment Twig `RuntimeLoaderInterface` resolving `#[AsTwigFunction]` and `#[AsTwigFilter]`
 * extension/runtime classes lazily on first template invocation instead of eagerly per HTTP request.
 */
final class LazyTwigRuntimeLoader implements RuntimeLoaderInterface
{
    /** @var WeakMap<TwigEnvironment, self>|null */
    private static ?WeakMap $environmentLoaders = null;

    /** @var array<class-string, object> */
    private array $instances = [];

    /** @var array<class-string, Closure(): object> */
    private array $factories = [];

    /**
     * Attaches (or retrieves the existing) `LazyTwigRuntimeLoader` bound to the given Twig environment.
     */
    public static function forEnvironment(TwigEnvironment $twig): self
    {
        if (self::$environmentLoaders === null) {
            /** @var WeakMap<TwigEnvironment, self> $map */
            $map = new WeakMap();
            self::$environmentLoaders = $map;
        }
        if (isset(self::$environmentLoaders[$twig])) {
            return self::$environmentLoaders[$twig];
        }

        $loader = new self();
        $twig->addRuntimeLoader($loader);
        self::$environmentLoaders[$twig] = $loader;

        return $loader;
    }

    /**
     * Registers an `AttributeExtension` backed by a lazy factory invoked only when a template calls it.
     *
     * @template T of object
     * @param class-string<T> $extensionClass
     * @param Closure(): T    $factory
     */
    public static function registerLazyExtension(
        TwigEnvironment $twig,
        string $extensionClass,
        Closure $factory,
    ): void {
        $loader = self::forEnvironment($twig);
        $loader->registerFactory($extensionClass, $factory);
        if (!$twig->hasExtension($extensionClass)) {
            $twig->addExtension(new AttributeExtension($extensionClass));
        }
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param Closure(): T    $factory
     */
    public function registerFactory(string $class, Closure $factory): void
    {
        $normalized = ltrim($class, '\\');
        /** @var class-string<T> $normalized */
        $this->factories[$normalized] = $factory;
        unset($this->instances[$normalized]);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param T               $instance
     */
    public function registerInstance(string $class, object $instance): void
    {
        $normalized = ltrim($class, '\\');
        /** @var class-string<T> $normalized */
        $this->instances[$normalized] = $instance;
        unset($this->factories[$normalized]);
    }

    /** {@inheritdoc} */
    public function load(string $class): ?object
    {
        $normalized = ltrim($class, '\\');
        if (isset($this->instances[$normalized])) {
            return $this->instances[$normalized];
        }
        if (isset($this->factories[$normalized])) {
            $instance = ($this->factories[$normalized])();
            $this->instances[$normalized] = $instance;
            unset($this->factories[$normalized]);

            return $instance;
        }

        return null;
    }
}
