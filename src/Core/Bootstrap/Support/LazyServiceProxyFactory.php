<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;
use ReflectionClass;

/**
 * Creates native PHP 8.4 lazy object proxies (`ReflectionClass::newLazyProxy`) for heavy presentation
 * controllers and subsystem adapters so unused module graphs are never instantiated during bootstrap.
 */
final readonly class LazyServiceProxyFactory
{
    /**
     * Wraps a concrete service/controller factory into an uninitialized PHP 8.4 lazy proxy instance.
     *
     * @template T of object
     * @param class-string<T> $className
     * @param Closure(): T    $factory
     * @return T
     */
    public static function proxy(string $className, Closure $factory): object
    {
        /** @var T */
        return (new ReflectionClass($className))
            ->newLazyProxy(static fn(object $_proxy): object => $factory());
    }
}
