<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Queue\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Automation\Queue\Domain\Repository\QueueRepositoryInterface;

/**
 * Job Handler Contract Interface.
 *
 * Handlers implement dedicated asynchronous execution logic for specific job types.
 *
 * @package App\Modules\Automation\Queue\Application\Handler
 */
interface JobHandlerInterface
{
    /**
     * Returns the unique job type string supported by this handler.
     *
     * @return string Job type machine name.
     */
    public function supports(): string;

    /**
     * Executes the background queue job in chunks with progress reporting and heartbeats.
     *
     * @param QueueJob $job Current job entity.
     * @param QueueRepositoryInterface $queueRepository Queue repository for heartbeat updates.
     * @return string Summary execution output text.
     */
    public function handle(QueueJob $job, QueueRepositoryInterface $queueRepository): string;
}
