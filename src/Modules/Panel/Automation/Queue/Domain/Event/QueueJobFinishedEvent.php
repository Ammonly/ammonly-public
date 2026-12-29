<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Domain\Event;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJob;
use DateTimeImmutable;

/**
 * Pure domain lifecycle event emitted when a background queue job finishes (completed or failed).
 *
 * Dispatched via Yii3 PSR-14 `EventDispatcherInterface` so notification bridges and telemetry
 * remain decoupled from worker loop internals.
 */
final readonly class QueueJobFinishedEvent
{
    public function __construct(
        public QueueJob $job,
        public bool $succeeded,
        public string $summary,
        public ?string $resultUrl,
        public DateTimeImmutable $finishedAt,
    ) {
    }
}
