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
use App\Modules\Automation\Application\Listener\WorkflowRecordLifecycleListener;
use App\Modules\Calendar\Application\Listener\CalendarInvitationRecordListener;
use App\Modules\Dav\Application\Listener\DavSyncRecordListener;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Yiisoft\EventDispatcher\Dispatcher\Dispatcher;
use Yiisoft\EventDispatcher\Provider\ListenerCollection;
use Yiisoft\EventDispatcher\Provider\Provider;

/**
 * System Event Dispatcher.
 *
 * Wraps Yii3 EventDispatcher and registers audit, DAV sync, workflow, and calendar invitation listeners.
 *
 * @package App\Core\Event
 */
final readonly class SystemEventDispatcher implements EventDispatcherInterface
{
    private Dispatcher $dispatcher;

    /**
     * SystemEventDispatcher constructor.
     *
     * @param SqlAuditRepository|ListenerProviderInterface $source Audit repository or listener provider.
     * @param EngineSettings|null $settings Engine settings repository.
     * @param DavSyncRecordListener|null $davListener Optional DAV sync event listener.
     * @param WorkflowRecordLifecycleListener|null $workflowListener Optional workflow event listener.
     * @param CalendarInvitationRecordListener|null $calendarListener Optional calendar invitation listener.
     */
    public function __construct(
        SqlAuditRepository|ListenerProviderInterface $source,
        ?EngineSettings $settings = null,
        ?DavSyncRecordListener $davListener = null,
        ?WorkflowRecordLifecycleListener $workflowListener = null,
        ?CalendarInvitationRecordListener $calendarListener = null,
        ?\App\Core\Sync\Application\Listener\SyncRecordLifecycleListener $syncListener = null,
        ?\App\Modules\User\Infrastructure\Listener\UserSessionRevocationListener $sessionListener = null,
    ) {
        if ($source instanceof ListenerProviderInterface) {
            $this->dispatcher = new Dispatcher($source);
            return;
        }

        $collection = new ListenerCollection();
        $createListener = new AuditCreateListener($source);
        $updateListener = new AuditUpdateListener($source);
        $deleteListener = new AuditDeleteListener($source);

        $collection = $collection
            ->add(static fn(RecordCreatedEvent $e) => ($createListener)($e), RecordCreatedEvent::class)
            ->add(static fn(RecordUpdatedEvent $e) => ($updateListener)($e), RecordUpdatedEvent::class)
            ->add(static fn(RecordDeletedEvent $e) => ($deleteListener)($e), RecordDeletedEvent::class);

        if ($davListener !== null) {
            $collection = $collection
                ->add(
                    static fn(RecordCreatedEvent $e) => $davListener->onRecordCreated($e),
                    RecordCreatedEvent::class
                )
                ->add(
                    static fn(RecordUpdatedEvent $e) => $davListener->onRecordUpdated($e),
                    RecordUpdatedEvent::class
                )
                ->add(
                    static fn(RecordDeletedEvent $e) => $davListener->onRecordDeleted($e),
                    RecordDeletedEvent::class
                );
        }

        if ($workflowListener !== null) {
            $collection = $collection
                ->add(
                    static fn(RecordCreatedEvent $e) => $workflowListener->onRecordCreated($e),
                    RecordCreatedEvent::class
                )
                ->add(
                    static fn(RecordUpdatedEvent $e) => $workflowListener->onRecordUpdated($e),
                    RecordUpdatedEvent::class
                )
                ->add(
                    static fn(RecordDeletedEvent $e) => $workflowListener->onRecordDeleted($e),
                    RecordDeletedEvent::class
                );
        }

        if ($calendarListener !== null) {
            $collection = $collection
                ->add(
                    static fn(RecordCreatedEvent $e) => $calendarListener->onRecordCreated($e),
                    RecordCreatedEvent::class
                )
                ->add(
                    static fn(RecordUpdatedEvent $e) => $calendarListener->onRecordUpdated($e),
                    RecordUpdatedEvent::class
                )
                ->add(
                    static fn(RecordDeletedEvent $e) => $calendarListener->onRecordDeleted($e),
                    RecordDeletedEvent::class
                );
        }

        if ($syncListener !== null) {
            $collection = $collection
                ->add(
                    static fn(RecordCreatedEvent $e) => $syncListener->onRecordCreated($e),
                    RecordCreatedEvent::class
                )
                ->add(
                    static fn(RecordUpdatedEvent $e) => $syncListener->onRecordUpdated($e),
                    RecordUpdatedEvent::class
                )
                ->add(
                    static fn(RecordDeletedEvent $e) => $syncListener->onRecordDeleted($e),
                    RecordDeletedEvent::class
                );
        }

        if ($sessionListener !== null) {
            $collection = $collection
                ->add(
                    static fn(RecordUpdatedEvent $e) => $sessionListener->onRecordUpdated($e),
                    RecordUpdatedEvent::class
                )
                ->add(
                    static fn(RecordDeletedEvent $e) => $sessionListener->onRecordDeleted($e),
                    RecordDeletedEvent::class
                );
        }

        if ($settings !== null) {
            $readListener = new AuditReadListener($source, $settings);
            $collection = $collection->add(
                static fn(RecordReadEvent $e) => ($readListener)($e),
                RecordReadEvent::class
            );
        }

        $this->dispatcher = new Dispatcher(new Provider($collection));
    }

    /**
     * Dispatches an event to relevant listeners.
     *
     * @param object $event Domain event instance.
     * @return object The passed event object.
     */
    public function dispatch(object $event): object
    {
        return $this->dispatcher->dispatch($event);
    }
}
