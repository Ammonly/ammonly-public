<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Event;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Record Deleted Domain Event.
 *
 * Dispatched via Yii3 EventDispatcher (PSR-14) after a successful
 * record delete operation. Contains a full snapshot of the deleted record.
 * Consumed by AuditDeleteListener.
 *
 * @package App\Core\Engine\Domain\Event
 */
final readonly class RecordDeletedEvent
{
    /**
     * RecordDeletedEvent constructor.
     *
     * @param string               $moduleName Module name where record was deleted.
     * @param int                  $recordId   Primary key of the deleted record.
     * @param array<string, mixed> $snapshot   Full data snapshot before deletion.
     * @param PermissionContext     $context    Security context of the actor.
     */
    public function __construct(
        public readonly string            $moduleName,
        public readonly int               $recordId,
        public readonly array             $snapshot,
        public readonly PermissionContext  $context,
    ) {
    }
}
