<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordReadEvent;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Infrastructure\Settings\EngineSettings;

/**
 * Audit Read Listener.
 *
 * PSR-14 event listener that conditionally writes READ audit entries.
 * Only writes when the engine_audit_read_log setting is enabled (1),
 * as read audit logging can generate high write volume.
 *
 * @package App\Core\Engine\Infrastructure\Listener
 */
final readonly class AuditReadListener
{
    /**
     * AuditReadListener constructor.
     *
     * @param AuditRepositoryInterface $audit         Audit log repository.
     * @param EngineSettings           $engineSettings Engine configuration settings.
     */
    public function __construct(
        private AuditRepositoryInterface $audit,
        private EngineSettings           $engineSettings,
    ) {
    }

    /**
     * Handles the RecordReadEvent by optionally writing an audit log entry.
     *
     * @param RecordReadEvent $event The dispatched event.
     */
    public function __invoke(RecordReadEvent $event): void
    {
        if (!$this->engineSettings->isAuditReadEnabled()) {
            return;
        }

        if (str_starts_with(strtolower($event->moduleName), 'logs_')) {
            return;
        }

        if (
            ($event->recordId === null && $event->filters === null)
            || ($event->recordId !== null && $event->recordId <= 0)
        ) {
            return;
        }

        $this->audit->logRead(
            $event->moduleName,
            $event->recordId,
            $event->filters,
            $event->context,
        );
    }
}
