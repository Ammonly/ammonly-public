<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Event;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Event\RecordDeletedEvent;
use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use Closure;
use Yiisoft\EventDispatcher\Provider\ListenerCollection;

/**
 * Extensible PSR-14 record and domain event listener registry for modules and `extensions/<slug>/Config/di.php`.
 *
 * Extension listeners execute BEFORE non-bypassable Core Audit listeners inside the active transaction so the
 * `FOR UPDATE` hash-chain lock window stays minimal; `SystemEventDispatcher` defers listener exceptions until
 * after Core Audit executes.
 */
final class RecordEventListenerRegistry implements ResettableCacheInterface
{
    private const string ANONYMOUS_CLASS_TOKEN = '@anonymous';

    /** @var array<string, array{0: class-string, 1: callable}> */
    private static array $globalListeners = [];

    /** @var array<string, array{0: class-string, 1: callable}> */
    private array $listeners = [];

    /**
     * @param iterable<object|array{0: class-string, 1: callable}> $subscribers
     */
    public function __construct(iterable $subscribers = [])
    {
        foreach ($subscribers as $subscriber) {
            if (is_array($subscriber) && isset($subscriber[0], $subscriber[1]) && is_callable($subscriber[1])) {
                $this->addListener((string) $subscriber[0], $subscriber[1]);
            } elseif (is_object($subscriber)) {
                $this->addLifecycleSubscriber($subscriber);
            }
        }
    }

    /**
     * @param class-string $eventClass
     */
    public static function registerGlobal(string $eventClass, callable $listener): void
    {
        RuntimeMemoryRegistry::register(self::class);
        self::$globalListeners[self::buildCallableDedupeKey($eventClass, $listener)] = [$eventClass, $listener];
    }

    public static function registerGlobalSubscriber(object $subscriber): void
    {
        RuntimeMemoryRegistry::register(self::class);
        foreach (self::extractSubscriberEntries($subscriber) as [$eventClass, $callback, $method]) {
            $key = self::buildSubscriberDedupeKey($eventClass, $subscriber, $method);
            self::$globalListeners[$key] = [$eventClass, $callback];
        }
    }

    public static function clearGlobalListeners(): void
    {
        self::$globalListeners = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearGlobalListeners();
    }

    /** @return list<array{0: class-string, 1: callable}> */
    public function getListeners(): array
    {
        return array_values($this->listeners);
    }

    public function mergeFrom(self $other): self
    {
        foreach ($other->listeners as $dedupeKey => $entry) {
            $this->listeners[$dedupeKey] = $entry;
        }

        return $this;
    }

    /**
     * @param class-string $eventClass
     */
    public function addListener(string $eventClass, callable $listener): self
    {
        $this->listeners[self::buildCallableDedupeKey($eventClass, $listener)] = [$eventClass, $listener];

        return $this;
    }

    public function addLifecycleSubscriber(object $subscriber): self
    {
        foreach (self::extractSubscriberEntries($subscriber) as [$eventClass, $callback, $method]) {
            $this->listeners[self::buildSubscriberDedupeKey($eventClass, $subscriber, $method)] = [
                $eventClass,
                $callback,
            ];
        }

        return $this;
    }

    public function appendToCollection(
        ListenerCollection $collection,
        bool $includeGlobals = true,
        ?callable $wrapper = null,
    ): ListenerCollection {
        $merged = $includeGlobals ? array_replace(self::$globalListeners, $this->listeners) : $this->listeners;
        foreach ($merged as [$eventClass, $listener]) {
            $effective = $wrapper !== null ? $wrapper($listener) : $listener;
            $collection = $collection->add($effective, $eventClass);
        }

        return $collection;
    }

    /**
     * Extracts record lifecycle (`onRecordCreated/Updated/Deleted`) and typed domain-event (`__invoke` / `on*`)
     * callbacks from a subscriber object.
     *
     * @return list<array{0: class-string, 1: callable}>
     */
    public static function extractLifecycleCallbacks(object $subscriber): array
    {
        return array_map(
            static fn(array $entry): array => [$entry[0], $entry[1]],
            self::extractSubscriberEntries($subscriber)
        );
    }

    /**
     * @return list<array{0: class-string, 1: callable, 2: string}>
     */
    private static function extractSubscriberEntries(object $subscriber): array
    {
        $bindings = [];
        $methodMap = [
            'onRecordCreated' => RecordCreatedEvent::class,
            'onRecordUpdated' => RecordUpdatedEvent::class,
            'onRecordDeleted' => RecordDeletedEvent::class,
        ];
        foreach ($methodMap as $method => $eventClass) {
            if (method_exists($subscriber, $method)) {
                $bindings[] = [$eventClass, static fn(object $event) => $subscriber->{$method}($event), $method];
            }
        }
        $reflection = new \ReflectionObject($subscriber);
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $refMethod) {
            $name = $refMethod->getName();
            if (isset($methodMap[$name]) || $refMethod->isStatic() || $refMethod->isAbstract()) {
                continue;
            }
            if ($name !== '__invoke' && (!str_starts_with($name, 'on') || strlen($name) <= 2)) {
                continue;
            }
            foreach (self::extractTypedParameterEventClasses($refMethod) as $eventClass) {
                $bindings[] = [$eventClass, static fn(object $event) => $subscriber->{$name}($event), $name];
            }
        }

        return $bindings;
    }

    /**
     * @return list<class-string>
     */
    private static function extractTypedParameterEventClasses(\ReflectionMethod $method): array
    {
        $params = $method->getParameters();
        if ($params === [] || $method->getNumberOfRequiredParameters() > 1) {
            return [];
        }
        $type = $params[0]->getType();
        $candidates = match (true) {
            $type instanceof \ReflectionNamedType => [$type],
            $type instanceof \ReflectionUnionType => $type->getTypes(),
            default => [],
        };
        $classes = [];
        foreach ($candidates as $candidate) {
            if ($candidate instanceof \ReflectionNamedType && !$candidate->isBuiltin()) {
                /** @var class-string $eventClass */
                $eventClass = $candidate->getName();
                $classes[] = $eventClass;
            }
        }

        return $classes;
    }

    private static function buildSubscriberDedupeKey(
        string $eventClass,
        object $subscriber,
        string $method = '',
    ): string {
        $suffix = $method !== '' ? ('::' . $method) : '';

        return $eventClass . '#' . self::formatObjectIdentity($subscriber, 'cls:') . $suffix;
    }

    private static function buildCallableDedupeKey(string $eventClass, callable $listener): string
    {
        if ($listener instanceof Closure) {
            $suffix = 'closure:' . spl_object_id($listener);
        } elseif (is_array($listener)) {
            $target = $listener[0];
            $prefix = is_object($target) ? self::formatObjectIdentity($target, '') : (string) $target;
            $suffix = 'method:' . $prefix . '::' . (string) $listener[1];
        } elseif (is_object($listener)) {
            $suffix = self::formatObjectIdentity($listener, 'invokable:');
        } else {
            $suffix = 'fn:' . (is_string($listener) ? $listener : 'callable');
        }

        return $eventClass . '#' . $suffix;
    }

    private static function formatObjectIdentity(object $instance, string $classPrefix): string
    {
        $cls = $instance::class;

        return str_contains($cls, self::ANONYMOUS_CLASS_TOKEN)
            ? ('obj:' . spl_object_id($instance))
            : ($classPrefix . $cls);
    }
}
