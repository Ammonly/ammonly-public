<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJobExecutionResult;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;

/**
 * Job Handler Contract Interface.
 *
 * Handlers implement dedicated asynchronous execution logic for specific job types.
 *
 * @package App\Modules\Panel\Automation\Queue\Application\Handler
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
     * @return string|QueueJobExecutionResult Summary execution output text or structured result with action URL.
     */
    public function handle(QueueJob $job, QueueRepositoryInterface $queueRepository): string|QueueJobExecutionResult;
}
