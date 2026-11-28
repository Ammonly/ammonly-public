<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Memory\Domain\Support;

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Zero-overhead O(1) registry tracking classes and callbacks holding active in-memory state
 * so RuntimeMemoryCleaner only touches classes that actually allocated memory.
 */
final class RuntimeMemoryRegistry
{
    /** @var array<class-string<ResettableCacheInterface>, true> */
    private static array $dirtyClasses = [];

    /** @var array<string, callable(): void> */
    private static array $cleanupCallbacks = [];

    /**
     * Marks a ResettableCacheInterface implementation as holding live static data.
     *
     * @param class-string<ResettableCacheInterface> $className
     */
    public static function register(string $className): void
    {
        self::$dirtyClasses[$className] = true;
    }

    /**
     * Registers a one-off or named cleanup callback to be invoked on memory reset.
     *
     * @param string           $identifier Unique callback key.
     * @param callable(): void $callback   Cleanup closure releasing retained buffers.
     */
    public static function registerCallback(string $identifier, callable $callback): void
    {
        if ($identifier !== '') {
            self::$cleanupCallbacks[$identifier] = $callback;
        }
    }

    /**
     * Unregisters a previously registered cleanup callback.
     */
    public static function unregisterCallback(string $identifier): void
    {
        unset(self::$cleanupCallbacks[$identifier]);
    }

    /**
     * Atomically returns and clears the list of dirty ResettableCacheInterface class names.
     *
     * @return list<class-string<ResettableCacheInterface>>
     */
    public static function drainClasses(): array
    {
        $classes = array_keys(self::$dirtyClasses);
        self::$dirtyClasses = [];

        return $classes;
    }

    /**
     * Atomically returns and clears registered cleanup callbacks.
     *
     * @return array<string, callable(): void>
     */
    public static function drainCallbacks(): array
    {
        $callbacks = self::$cleanupCallbacks;
        self::$cleanupCallbacks = [];

        return $callbacks;
    }

    /**
     * Returns currently tracked dirty class names without clearing them.
     *
     * @return list<class-string<ResettableCacheInterface>>
     */
    public static function inspectRegisteredClasses(): array
    {
        return array_keys(self::$dirtyClasses);
    }

    /**
     * Clears registry tracking tables without invoking callbacks.
     */
    public static function clear(): void
    {
        self::$dirtyClasses = [];
        self::$cleanupCallbacks = [];
    }
}
