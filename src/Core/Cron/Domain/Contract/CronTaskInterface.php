<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Cron Task Execution Domain Interface.
 *
 * Domain contract for all executable Cron background tasks.
 *
 * @package App\Core\Cron\Domain\Contract
 */
interface CronTaskInterface
{
    /**
     * Executes cron task logic and returns execution log output string.
     *
     * @return string Execution log output details.
     */
    public function run(): string;
}
