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
use Yiisoft\EventDispatcher\Provider\ListenerCollection;

/**
 * Extensible PSR-14 record and domain event listener registry for modules and `extensions/<slug>/Config/di.php`.
 *
 * Appends module and extension listeners AFTER non-bypassable Core Audit and Session Revocation listeners.
 */
final class RecordEventListenerRegistry implements ResettableCacheInterface
{
    /** @var list<array{0: class-string, 1: callable}> */
    private static array $globalListeners = [];

    /** @var list<array{0: class-string, 1: callable}> */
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
        self::$globalListeners[] = [$eventClass, $listener];
    }

    public static function registerGlobalSubscriber(object $subscriber): void
    {
        RuntimeMemoryRegistry::register(self::class);
        foreach (self::extractLifecycleCallbacks($subscriber) as [$eventClass, $callback]) {
            self::$globalListeners[] = [$eventClass, $callback];
        }
    }

    public static function resetMemoryState(): void
    {
        self::$globalListeners = [];
    }

    /**
     * @param class-string $eventClass
     */
    public function addListener(string $eventClass, callable $listener): self
    {
        $this->listeners[] = [$eventClass, $listener];

        return $this;
    }

    public function addLifecycleSubscriber(object $subscriber): self
    {
        foreach (self::extractLifecycleCallbacks($subscriber) as [$eventClass, $callback]) {
            $this->listeners[] = [$eventClass, $callback];
        }

        return $this;
    }

    public function appendToCollection(ListenerCollection $collection, bool $includeGlobals = true): ListenerCollection
    {
        $merged = $includeGlobals ? [...self::$globalListeners, ...$this->listeners] : $this->listeners;
        foreach ($merged as [$eventClass, $listener]) {
            $collection = $collection->add($listener, $eventClass);
        }

        return $collection;
    }

    /**
     * @return list<array{0: class-string, 1: callable}>
     */
    public static function extractLifecycleCallbacks(object $subscriber): array
    {
        $bindings = [];
        $methodMap = [
            'onRecordCreated' => RecordCreatedEvent::class,
            'onRecordUpdated' => RecordUpdatedEvent::class,
            'onRecordDeleted' => RecordDeletedEvent::class,
        ];
        foreach ($methodMap as $method => $eventClass) {
            if (method_exists($subscriber, $method)) {
                $bindings[] = [$eventClass, static fn(object $event) => $subscriber->{$method}($event)];
            }
        }

        return $bindings;
    }
}
