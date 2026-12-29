<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapWorkflowFactory;
use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Workflows\Application\Service\GatekeeperIngestDrainService;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowDagEngine;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowRepository;
use PDO;
use Psr\Container\ContainerInterface;

/**
 * Scheduled CRON task draining buffered `public/w/gate.php` events and purging expired replay lock files.
 *
 * @package App\Modules\Panel\Automation\Queue\Application\Task
 */
final readonly class DrainGatekeeperIngestTask implements CronTaskInterface
{
    public function __construct(
        private ?GatekeeperIngestDrainService $drainService = null,
        private ?PDO $pdo = null,
        private ?ContainerInterface $container = null,
        private ?string $tablePrefix = null,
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
        if ($this->container !== null && $this->container->has(GatekeeperIngestDrainService::class)) {
            $resolved = $this->container->get(GatekeeperIngestDrainService::class);
            if ($resolved instanceof GatekeeperIngestDrainService) {
                return $resolved;
            }
        }

        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $prefix = $this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $repo = $pdo !== null ? new SqlWorkflowRepository($pdo, $prefix) : null;
        $engine = ($pdo !== null && $repo !== null)
            ? new WorkflowDagEngine(
                $repo,
                $pdo,
                $prefix,
                crudServiceResolver: BootstrapWorkflowFactory::createLazyCrudResolver(
                    $pdo,
                    $prefix,
                    $this->container
                )
            )
            : null;

        return new GatekeeperIngestDrainService($engine, null, $repo);
    }
}
