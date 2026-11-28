<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Queue\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Modules\Automation\Application\Service\GatekeeperIngestDrainService;
use App\Modules\Automation\Application\Service\WorkflowDagEngine;
use App\Modules\Automation\Infrastructure\Repository\SqlWorkflowRepository;
use PDO;

/**
 * Scheduled CRON task draining buffered `public/w/gate.php` events and purging expired replay lock files.
 *
 * @package App\Modules\Automation\Queue\Application\Task
 */
final readonly class DrainGatekeeperIngestTask implements CronTaskInterface
{
    public function __construct(
        private ?GatekeeperIngestDrainService $drainService = null,
        private ?PDO $pdo = null,
    ) {
    }

    public function run(): string
    {
        $service = $this->drainService ?? $this->buildDefaultDrainService();
        $stats = $service->drainAndCleanup();

        return sprintf(
            'Gatekeeper ingest drain complete: processed=%d, failed=%d, locks_purged=%d.',
            $stats['processed'],
            $stats['failed'],
            $stats['locks_purged']
        );
    }

    private function buildDefaultDrainService(): GatekeeperIngestDrainService
    {
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();

        $repo = $pdo !== null ? new SqlWorkflowRepository($pdo) : null;
        $engine = ($pdo !== null && $repo !== null) ? new WorkflowDagEngine($repo, $pdo) : null;

        return new GatekeeperIngestDrainService($engine, null, $repo);
    }
}
