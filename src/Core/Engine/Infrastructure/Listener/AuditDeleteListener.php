<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordDeletedEvent;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;

/**
 * Audit Delete Listener.
 *
 * PSR-14 event listener that writes a DELETE audit log entry with a
 * full record snapshot whenever a RecordDeletedEvent is dispatched.
 *
 * @package App\Core\Engine\Infrastructure\Listener
 */
final readonly class AuditDeleteListener
{
    /**
     * AuditDeleteListener constructor.
     *
     * @param AuditRepositoryInterface $audit Audit log repository.
     */
    public function __construct(private AuditRepositoryInterface $audit)
    {
    }

    /**
     * Handles the RecordDeletedEvent by writing a snapshot audit log entry.
     *
     * @param RecordDeletedEvent $event The dispatched event.
     */
    public function __invoke(RecordDeletedEvent $event): void
    {
        $this->audit->logDelete(
            $event->moduleName,
            $event->recordId,
            $event->snapshot,
            $event->context,
        );
    }
}
