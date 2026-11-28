<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;

/**
 * Audit Update Listener.
 *
 * PSR-14 event listener that writes field-level UPDATE audit log entries
 * whenever a RecordUpdatedEvent is dispatched by the engine.
 *
 * @package App\Core\Engine\Infrastructure\Listener
 */
final readonly class AuditUpdateListener
{
    /**
     * AuditUpdateListener constructor.
     *
     * @param AuditRepositoryInterface $audit Audit log repository.
     */
    public function __construct(private AuditRepositoryInterface $audit)
    {
    }

    /**
     * Handles the RecordUpdatedEvent by writing field-level audit log entries.
     *
     * @param RecordUpdatedEvent $event The dispatched event.
     */
    public function __invoke(RecordUpdatedEvent $event): void
    {
        $this->audit->logUpdate(
            $event->moduleName,
            $event->recordId,
            $event->diff,
            $event->context,
        );
    }
}
