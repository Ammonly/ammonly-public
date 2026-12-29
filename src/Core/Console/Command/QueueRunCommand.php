<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Console\Kernel\CliTierContainerFactory;
use App\Core\Cron\Application\Service\CronTaskResolver;
use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Modules\Panel\Automation\Queue\Application\Task\ProcessQueueTask;
use App\Modules\Workspace\Desk\Emails\Application\Task\ProcessMailQueueTask;
use Exception;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Queue Worker Console Command.
 *
 * @package App\Core\Console\Command
 */
final class QueueRunCommand extends Command
{
    /**
     * QueueRunCommand constructor.
     *
     * @param CronTaskInterface|null $queueWorker Optional queue task worker.
     * @param CronTaskInterface|null $mailWorker  Optional mail queue task worker.
     * @param string|null            $basePath    Application root used to build the tier-scoped CLI DI container.
     */
    public function __construct(
        private ?CronTaskInterface $queueWorker = null,
        private ?CronTaskInterface $mailWorker = null,
        private ?ContainerInterface $container = null,
        private readonly ?string $basePath = null,
    ) {
        parent::__construct('queue:run');
    }

    /** {@inheritdoc} */
    protected function configure(): void
    {
        $this->setDescription('Executes all pending task queue jobs and mail queue items.');
    }

    /** {@inheritdoc} */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hasFailure = false;

        $output->writeln('<info>[1/2] Processing general background task queue...</info>');
        try {
            $queueWorker = $this->queueWorker ?? $this->resolveTaskFromContainer(ProcessQueueTask::class);
            $resQueue = $queueWorker->run();
            $output->writeln("Result: {$resQueue}");
        } catch (Exception | \ValueError $e) {
            $hasFailure = true;
            $output->writeln(sprintf('<error>Queue worker failed: %s</error>', $e->getMessage()));
        }

        $output->writeln('<info>[2/2] Processing outgoing email queue...</info>');
        try {
            $mailWorker = $this->mailWorker ?? $this->resolveTaskFromContainer(ProcessMailQueueTask::class);
            $resMail = $mailWorker->run();
            $output->writeln("Result: {$resMail}");
        } catch (Exception | \ValueError $e) {
            $hasFailure = true;
            $output->writeln(sprintf('<error>Mail queue worker failed: %s</error>', $e->getMessage()));
        }

        return $hasFailure ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @param class-string<CronTaskInterface> $taskClass
     */
    private function resolveTaskFromContainer(string $taskClass): CronTaskInterface
    {
        if ($this->container === null && $this->basePath !== null) {
            $this->container = CliTierContainerFactory::createForConfiguredTier($this->basePath);
        }

        return (new CronTaskResolver($this->container))->resolve($taskClass);
    }
}
