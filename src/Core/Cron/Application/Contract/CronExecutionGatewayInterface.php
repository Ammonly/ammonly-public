<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Contract for in-process cron task execution, locking, logging, and maintenance gateway.
 *
 * @package App\Core\Cron\Application\Contract
 */
interface CronExecutionGatewayInterface
{
    /**
     * Lists all active cron jobs.
     */
    public function tasks(?ServerRequestInterface $request = null): ResponseInterface;

    /**
     * Acquires lock on a cron job.
     */
    public function lock(int $jobId, ?ServerRequestInterface $request = null): ResponseInterface;

    /**
     * Releases lock and saves execution status.
     */
    public function unlock(ServerRequestInterface $request, int $jobId): ResponseInterface;

    /**
     * Inserts a cron execution log record.
     */
    public function log(ServerRequestInterface $request): ResponseInterface;

    /**
     * Unlocks timed-out jobs and logs the error.
     */
    public function unlockTimeout(ServerRequestInterface $request, int $jobId): ResponseInterface;

    /**
     * Cleans up expired user sessions.
     */
    public function cleanupSessions(ServerRequestInterface $request): ResponseInterface;

    /**
     * Cleans up old cron execution logs.
     */
    public function cleanupLogs(ServerRequestInterface $request): ResponseInterface;
}
