<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Event\RecordEventListenerRegistry;
use LogicException;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Aggregates multi-value module and extension DI keys so multiple modules and extensions coexist cleanly.
 */
final readonly class ModuleDiKeyAggregator
{
    public const string DI_PROFILES_KEY = 'di.profiles';
    public const string SYNC_HANDLERS_KEY = 'sync.extension_handlers';
    public const string UITYPE_DEFS_KEY = 'engine.uitype_definitions';
    public const string FIELD_PATTERN_FUNCTIONS_KEY = 'engine.field_pattern_functions';
    public const string FIELD_UI_WIDGETS_KEY = 'engine.field_ui_widgets';
    public const string FIELD_DUPLICATE_MATCHERS_KEY = 'engine.field_duplicate_matchers';
    public const string POST_PERSIST_ACTIONS_KEY = 'engine.post_persist_actions';
    public const string RELATION_MM_HOOKS_KEY = 'engine.relation_mm_link_hooks';
    public const string RECORD_LIFECYCLE_HOOKS_KEY = 'engine.record_lifecycle_hooks';
    public const string EXTENDED_ACTION_FACTORIES_KEY = 'engine.extended_action_factories';

    /** @var list<string> */
    private const array LIST_KEYS = [
        self::SYNC_HANDLERS_KEY,
        self::UITYPE_DEFS_KEY,
        self::FIELD_PATTERN_FUNCTIONS_KEY,
        self::FIELD_UI_WIDGETS_KEY,
        self::FIELD_DUPLICATE_MATCHERS_KEY,
        self::RELATION_MM_HOOKS_KEY,
        self::RECORD_LIFECYCLE_HOOKS_KEY,
    ];

    /** @var list<string> */
    private const array MAP_KEYS = [
        self::POST_PERSIST_ACTIONS_KEY,
        self::EXTENDED_ACTION_FACTORIES_KEY,
    ];

    /**
     * Merges a single DI definition entry into `$definitions`, aggregating multi-value keys.
     *
     * @param array<string, mixed> $definitions
     */
    public static function mergeEntry(
        array &$definitions,
        string $key,
        mixed $definition,
        bool $isExtension = false,
        string $source = '',
    ): void {
        if ($key === self::DI_PROFILES_KEY || $definition === null) {
            return;
        }
        if ($key === RecordEventListenerRegistry::class) {
            self::mergeListenerRegistry($definitions, $key, $definition);
        } elseif (in_array($key, self::LIST_KEYS, true)) {
            self::mergeListEntry($definitions, $key, $definition);
        } elseif (in_array($key, self::MAP_KEYS, true)) {
            self::mergeMapEntry($definitions, $key, $definition);
        } else {
            if ($isExtension && array_key_exists($key, $definitions)) {
                $origin = $source !== '' ? basename($source) : 'extension';
                error_log(sprintf("[ModuleDiRegistry] Extension '%s' overrides DI key '%s'.", $origin, $key));
            }
            $definitions[$key] = $definition;
        }
    }

    /**
     * Merges multiple DI definition maps in order, aggregating multi-value keys and skipping null placeholders.
     *
     * @param array<string, mixed> ...$definitionMaps
     * @return array<string, mixed>
     */
    public static function mergeDefinitions(array ...$definitionMaps): array
    {
        $merged = [];
        foreach ($definitionMaps as $map) {
            foreach ($map as $key => $definition) {
                if ($definition !== null) {
                    self::mergeEntry($merged, (string) $key, $definition);
                }
            }
        }

        return $merged;
    }

    /**
     * Resolves an aggregated list DI key from module + extension definitions without requiring a full HTTP container.
     *
     * @param array<string, mixed> $services
     * @return list<mixed>
     */
    public static function resolveListFromBasePath(
        string $basePath,
        ?string $activeProfile,
        string $key,
        array $services = [],
    ): array {
        $raw = self::lookupCombinedKey($basePath, $activeProfile, $key);
        if ($raw === null) {
            return [];
        }
        $resolved = self::resolveEntry($raw, self::createLightweightContainer($services));
        if (!is_iterable($resolved)) {
            return [];
        }
        $items = [];
        foreach ($resolved as $item) {
            $items[] = $item;
        }

        return $items;
    }

    /**
     * Resolves an aggregated associative-map DI key from module + extension definitions.
     *
     * @param array<string, mixed> $services
     * @return array<string, mixed>
     */
    public static function resolveMapFromBasePath(
        string $basePath,
        ?string $activeProfile,
        string $key,
        array $services = [],
    ): array {
        $raw = self::lookupCombinedKey($basePath, $activeProfile, $key);
        if ($raw === null) {
            return [];
        }
        $resolved = self::resolveEntry($raw, self::createLightweightContainer($services));
        if (!is_iterable($resolved)) {
            return [];
        }
        $map = [];
        foreach ($resolved as $entryKey => $value) {
            $map[(string) $entryKey] = $value;
        }

        return $map;
    }

    private static function lookupCombinedKey(string $basePath, ?string $activeProfile, string $key): mixed
    {
        if ($basePath === '' || !is_dir($basePath)) {
            return null;
        }
        $combined = self::mergeDefinitions(
            ModuleDiRegistry::loadModuleDefinitions($basePath, $activeProfile),
            ModuleDiRegistry::loadExtensionOverrideDefinitions($basePath, $activeProfile),
        );

        return $combined[$key] ?? null;
    }

    /** @param array<string, mixed> $services */
    private static function createLightweightContainer(array $services): ContainerInterface
    {
        $filtered = array_filter($services, static fn(mixed $v): bool => $v !== null);

        return new readonly class ($filtered) implements ContainerInterface {
            /** @param array<string, mixed> $entries */
            public function __construct(private array $entries)
            {
            }

            public function get(string $id): mixed
            {
                if (!array_key_exists($id, $this->entries)) {
                    throw new class ("Service '{$id}' is not bound.") extends LogicException
                        implements NotFoundExceptionInterface {
                    };
                }

                return $this->entries[$id];
            }

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->entries);
            }
        };
    }

    /** @param array<string, mixed> $definitions */
    private static function mergeListenerRegistry(array &$definitions, string $key, mixed $incoming): void
    {
        if (!array_key_exists($key, $definitions)) {
            $definitions[$key] = $incoming;
            return;
        }
        $previous = $definitions[$key];
        $definitions[$key] = static function (
            ContainerInterface $c
        ) use ($previous, $incoming): RecordEventListenerRegistry {
            $merged = new RecordEventListenerRegistry();
            foreach ([$previous, $incoming] as $entry) {
                $resolved = self::resolveEntry($entry, $c);
                if ($resolved instanceof RecordEventListenerRegistry) {
                    $merged->mergeFrom($resolved);
                } elseif (is_iterable($resolved)) {
                    $merged->mergeFrom(new RecordEventListenerRegistry($resolved));
                }
            }

            return $merged;
        };
    }

    /** @param array<string, mixed> $definitions */
    private static function mergeListEntry(array &$definitions, string $key, mixed $incoming): void
    {
        if (!array_key_exists($key, $definitions)) {
            $definitions[$key] = $incoming;
            return;
        }
        $previous = $definitions[$key];
        $definitions[$key] = static function (ContainerInterface $c) use ($previous, $incoming): array {
            $items = [];
            foreach ([$previous, $incoming] as $entry) {
                $resolved = self::resolveEntry($entry, $c);
                if (is_iterable($resolved)) {
                    foreach ($resolved as $item) {
                        $items[] = $item;
                    }
                }
            }

            return $items;
        };
    }

    /** @param array<string, mixed> $definitions */
    private static function mergeMapEntry(array &$definitions, string $key, mixed $incoming): void
    {
        if (!array_key_exists($key, $definitions)) {
            $definitions[$key] = $incoming;
            return;
        }
        $previous = $definitions[$key];
        $definitions[$key] = static function (ContainerInterface $c) use ($previous, $incoming): array {
            $map = [];
            foreach ([$previous, $incoming] as $entry) {
                $resolved = self::resolveEntry($entry, $c);
                if (is_iterable($resolved)) {
                    foreach ($resolved as $actionKey => $handler) {
                        $map[(string) $actionKey] = $handler;
                    }
                }
            }

            return $map;
        };
    }

    private static function resolveEntry(mixed $entry, ContainerInterface $container): mixed
    {
        if (is_callable($entry)) {
            return $entry($container);
        }
        if (is_string($entry) && $container->has($entry)) {
            return $container->get($entry);
        }

        return $entry;
    }
}
