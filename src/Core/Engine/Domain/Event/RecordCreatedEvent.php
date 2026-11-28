<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Event;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Record Created Domain Event.
 *
 * Dispatched via Yii3 EventDispatcher (PSR-14) after a successful
 * record creation operation. Consumed by AuditCreateListener.
 *
 * @package App\Core\Engine\Domain\Event
 */
final readonly class RecordCreatedEvent
{
    /**
     * RecordCreatedEvent constructor.
     *
     * @param string            $moduleName Module name where record was created.
     * @param int               $recordId   Primary key of the newly created record.
     * @param array<string, mixed> $payload Full snapshot of the created record data.
     * @param PermissionContext $context    Security context of the actor.
     */
    public function __construct(
        public readonly string            $moduleName,
        public readonly int               $recordId,
        public readonly array             $payload,
        public readonly PermissionContext  $context,
    ) {
    }
}
