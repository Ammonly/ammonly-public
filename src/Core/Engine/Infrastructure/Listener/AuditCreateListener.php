<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;

/**
 * Audit Create Listener.
 *
 * PSR-14 event listener that writes a CREATE audit log entry
 * whenever a RecordCreatedEvent is dispatched by the engine.
 *
 * @package App\Core\Engine\Infrastructure\Listener
 */
final readonly class AuditCreateListener
{
    /**
     * AuditCreateListener constructor.
     *
     * @param AuditRepositoryInterface $audit Audit log repository.
     */
    public function __construct(private AuditRepositoryInterface $audit)
    {
    }

    /**
     * Handles the RecordCreatedEvent by writing an audit log entry.
     *
     * @param RecordCreatedEvent $event The dispatched event.
     */
    public function __invoke(RecordCreatedEvent $event): void
    {
        $this->audit->logCreate(
            $event->moduleName,
            $event->recordId,
            $event->payload,
            $event->context,
        );
    }
}
