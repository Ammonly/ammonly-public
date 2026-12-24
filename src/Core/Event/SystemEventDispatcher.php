<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Event;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Event\RecordDeletedEvent;
use App\Core\Engine\Domain\Event\RecordReadEvent;
use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Core\Engine\Infrastructure\Listener\AuditCreateListener;
use App\Core\Engine\Infrastructure\Listener\AuditDeleteListener;
use App\Core\Engine\Infrastructure\Listener\AuditReadListener;
use App\Core\Engine\Infrastructure\Listener\AuditUpdateListener;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Engine\Infrastructure\Settings\EngineSettings;
use App\Core\RecordWidget\Application\Listener\RecordTimelineReadStampListener;
use Error;
use Exception;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Throwable;
use Yiisoft\EventDispatcher\Dispatcher\Dispatcher;
use Yiisoft\EventDispatcher\Provider\ListenerCollection;
use Yiisoft\EventDispatcher\Provider\Provider;

/**
 * Decoupled Core PSR-14 Event Dispatcher with non-bypassable Core Audit & Session Revocation
 * and an extensible `RecordEventListenerRegistry` seam (zero `App\Modules\*` imports in `App\Core`).
 *
 * Registers non-bypassable `AuditCreateListener`, `AuditUpdateListener`, and `AuditDeleteListener`
 * LAST inside the active transaction so the `FOR UPDATE` hash-chain lock window is minimized and
 * never held across Workflow DAG, Sync, DAV, Calendar, or extension listener execution.
 * Exceptions raised by extension listeners are deferred until after Core Audit executes so an
 * extension failure can never skip audit logging, then rethrown to roll back the transaction.
 */
final class SystemEventDispatcher implements EventDispatcherInterface
{
    private Dispatcher $dispatcher;
    private ?\stdClass $deferredExtensionError = null;
    private ?SqlAuditRepository $auditRepo = null;
    private ?EngineSettings $settings = null;
    /** @var list<object|null> */
    private array $moduleListeners = [];
    private ?object $sessionListener = null;
    private ?RecordEventListenerRegistry $extensionRegistry = null;

    public function __construct(
        SqlAuditRepository|ListenerProviderInterface $source,
        ?EngineSettings $settings = null,
        ?object $davListener = null,
        ?object $workflowListener = null,
        ?object $calendarListener = null,
        ?object $syncListener = null,
        ?object $sessionListener = null,
    ) {
        if ($source instanceof ListenerProviderInterface) {
            $this->dispatcher = new Dispatcher($source);

            return;
        }

        $slot = (object) ['first' => null];
        $this->auditRepo = $source;
        $this->settings = $settings;
        $this->moduleListeners = [$davListener, $workflowListener, $calendarListener, $syncListener];
        $this->sessionListener = $sessionListener;
        $collection = self::buildProviderCollection(
            $source,
            $settings,
            $this->moduleListeners,
            $sessionListener,
            null,
            $slot
        );

        $this->dispatcher = new Dispatcher(new Provider($collection));
        $this->deferredExtensionError = $slot;
    }

    /**
     * @param list<object|null> $moduleListeners
     */
    public static function createWithRegistry(
        SqlAuditRepository $auditRepo,
        ?EngineSettings $settings = null,
        array $moduleListeners = [],
        ?object $sessionListener = null,
        ?RecordEventListenerRegistry $extensionRegistry = null,
    ): self {
        $slot = (object) ['first' => null];
        $collection = self::buildProviderCollection(
            $auditRepo,
            $settings,
            $moduleListeners,
            $sessionListener,
            $extensionRegistry,
            $slot
        );

        $instance = new self(new Provider($collection));
        $instance->deferredExtensionError = $slot;
        $instance->auditRepo = $auditRepo;
        $instance->settings = $settings;
        $instance->moduleListeners = $moduleListeners;
        $instance->sessionListener = $sessionListener;
        $instance->extensionRegistry = $extensionRegistry;

        return $instance;
    }

    /**
     * Attaches or merges DI-discovered extension listeners into this dispatcher while preserving Core Audit order.
     */
    public function attachExtensionRegistry(?RecordEventListenerRegistry $extensionRegistry): void
    {
        if ($extensionRegistry === null || $this->auditRepo === null || $this->deferredExtensionError === null) {
            return;
        }
        $merged = new RecordEventListenerRegistry();
        if ($this->extensionRegistry !== null) {
            $merged->mergeFrom($this->extensionRegistry);
        }
        $merged->mergeFrom($extensionRegistry);
        $this->extensionRegistry = $merged;

        $collection = self::buildProviderCollection(
            $this->auditRepo,
            $this->settings,
            $this->moduleListeners,
            $this->sessionListener,
            $merged,
            $this->deferredExtensionError
        );
        $this->dispatcher = new Dispatcher(new Provider($collection));
    }

    /**
     * @param list<object|null> $moduleListeners
     */
    private static function buildProviderCollection(
        SqlAuditRepository $auditRepo,
        ?EngineSettings $settings,
        array $moduleListeners,
        ?object $sessionListener,
        ?RecordEventListenerRegistry $extensionRegistry,
        \stdClass $errorSlot,
    ): ListenerCollection {
        $collection = self::registerPreModuleCoreListeners($auditRepo, $sessionListener);
        $moduleRegistry = new RecordEventListenerRegistry(array_values(array_filter($moduleListeners)));
        $collection = $moduleRegistry->appendToCollection($collection, includeGlobals: false);
        $isolator = static function (callable $listener) use ($errorSlot): callable {
            return static function (object $event) use ($listener, $errorSlot): void {
                try {
                    $listener($event);
                } catch (Exception|Error $e) {
                    error_log('[SystemEventDispatcher] Extension listener failed: ' . $e->getMessage());
                    $errorSlot->first ??= $e;
                }
            };
        };
        $collection = ($extensionRegistry ?? new RecordEventListenerRegistry())
            ->appendToCollection($collection, includeGlobals: true, wrapper: $isolator);

        return self::appendNonBypassableAuditListeners($collection, $auditRepo, $settings);
    }

    public function dispatch(object $event): object
    {
        if ($this->deferredExtensionError === null) {
            return $this->dispatcher->dispatch($event);
        }
        $previous = $this->deferredExtensionError->first;
        $this->deferredExtensionError->first = null;
        try {
            $result = $this->dispatcher->dispatch($event);
            /** @var Throwable|null $deferred */
            $deferred = $this->deferredExtensionError->first;
        } finally {
            $this->deferredExtensionError->first = $previous;
        }
        if ($deferred !== null) {
            throw $deferred;
        }

        return $result;
    }

    private static function registerPreModuleCoreListeners(
        SqlAuditRepository $auditRepo,
        ?object $sessionListener,
    ): ListenerCollection {
        $readStamp = new RecordTimelineReadStampListener($auditRepo->getPdo());

        $collection = (new ListenerCollection())
            ->add(static fn(RecordCreatedEvent $e) => $readStamp->onRecordCreated($e), RecordCreatedEvent::class)
            ->add(static fn(RecordUpdatedEvent $e) => $readStamp->onRecordUpdated($e), RecordUpdatedEvent::class);

        if ($sessionListener !== null) {
            foreach (RecordEventListenerRegistry::extractLifecycleCallbacks($sessionListener) as [$evt, $cb]) {
                $collection = $collection->add($cb, $evt);
            }
        }

        return $collection;
    }

    private static function appendNonBypassableAuditListeners(
        ListenerCollection $collection,
        SqlAuditRepository $auditRepo,
        ?EngineSettings $settings,
    ): ListenerCollection {
        $createListener = new AuditCreateListener($auditRepo);
        $updateListener = new AuditUpdateListener($auditRepo);
        $deleteListener = new AuditDeleteListener($auditRepo);

        $collection = $collection
            ->add(static fn(RecordCreatedEvent $e) => ($createListener)($e), RecordCreatedEvent::class)
            ->add(static fn(RecordUpdatedEvent $e) => ($updateListener)($e), RecordUpdatedEvent::class)
            ->add(static fn(RecordDeletedEvent $e) => ($deleteListener)($e), RecordDeletedEvent::class);

        if ($settings !== null) {
            $readListener = new AuditReadListener($auditRepo, $settings);
            $collection = $collection->add(
                static fn(RecordReadEvent $e) => ($readListener)($e),
                RecordReadEvent::class
            );
        }

        return $collection;
    }
}
