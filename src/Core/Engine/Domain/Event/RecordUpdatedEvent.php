<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Event;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Record Updated Domain Event.
 *
 * Dispatched via Yii3 EventDispatcher (PSR-14) after a successful
 * record update operation. Contains the field-level diff for audit.
 * Consumed by AuditUpdateListener.
 *
 * @package App\Core\Engine\Domain\Event
 */
final readonly class RecordUpdatedEvent
{
    /**
     * RecordUpdatedEvent constructor.
     *
     * @param string               $moduleName Module name where record was updated.
     * @param int                  $recordId   Primary key of the updated record.
     * @param array<string, array{old: mixed, new: mixed}> $diff Field-level diff map.
     * @param PermissionContext     $context    Security context of the actor.
     */
    public function __construct(
        public readonly string            $moduleName,
        public readonly int               $recordId,
        public readonly array             $diff,
        public readonly PermissionContext  $context,
    ) {
    }
}
