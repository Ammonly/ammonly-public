<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Event;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Record Read Domain Event.
 *
 * Dispatched via Yii3 EventDispatcher (PSR-14) after a successful
 * read or list operation when audit read logging is enabled.
 * Consumed by AuditReadListener.
 *
 * @package App\Core\Engine\Domain\Event
 */
final readonly class RecordReadEvent
{
    /**
     * RecordReadEvent constructor.
     *
     * @param string               $moduleName Module name where records were read.
     * @param int|null             $recordId   Single record ID or null for list read.
     * @param array<string, mixed>|null $filters Active filters snapshot for list reads.
     * @param PermissionContext     $context    Security context of the actor.
     */
    public function __construct(
        public readonly string            $moduleName,
        public readonly ?int              $recordId,
        public readonly ?array            $filters,
        public readonly PermissionContext  $context,
    ) {
    }
}
