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
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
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
 */
final readonly class SystemEventDispatcher implements EventDispatcherInterface
{
    private Dispatcher $dispatcher;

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

        $collection = self::buildProviderCollection(
            $source,
            $settings,
            [$davListener, $workflowListener, $calendarListener, $syncListener],
            $sessionListener,
            null
        );

        $this->dispatcher = new Dispatcher(new Provider($collection));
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
        $collection = self::buildProviderCollection(
            $auditRepo,
            $settings,
            $moduleListeners,
            $sessionListener,
            $extensionRegistry
        );

        return new self(new Provider($collection));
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
    ): ListenerCollection {
        $collection = self::registerPreModuleCoreListeners($auditRepo, $sessionListener);
        $moduleRegistry = new RecordEventListenerRegistry(array_values(array_filter($moduleListeners)));
        $collection = $moduleRegistry->appendToCollection($collection, includeGlobals: false);
        $collection = ($extensionRegistry ?? new RecordEventListenerRegistry())
            ->appendToCollection($collection, includeGlobals: true);

        return self::appendNonBypassableAuditListeners($collection, $auditRepo, $settings);
    }

    public function dispatch(object $event): object
    {
        return $this->dispatcher->dispatch($event);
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
