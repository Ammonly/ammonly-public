<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Console\Kernel\CliTierContainerFactory;
use App\Core\Cron\Application\Service\CronRunner;
use App\Core\Database\MultiDbRouter;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use Exception;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Cron Execution Console Command.
 *
 * @package App\Core\Console\Command
 */
final class CronRunCommand extends Command
{
    /**
     * CronRunCommand constructor.
     *
     * @param CronRunner|null $cronRunner Optional runner instance.
     * @param string|null     $basePath   Application root used to build the tier-scoped CLI DI container.
     */
    public function __construct(
        private ?CronRunner $cronRunner = null,
        private readonly ?ContainerInterface $container = null,
        private readonly ?string $basePath = null,
    ) {
        parent::__construct('cron:run');
    }

    /** {@inheritdoc} */
    protected function configure(): void
    {
        $this->setDescription('Executes all eligible scheduled background cron tasks.');
    }

    /** {@inheritdoc} */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<info>Starting scheduled task runner...</info>');
        $runner = $this->resolveRunner($output);
        if ($runner === null) {
            return Command::FAILURE;
        }

        try {
            $results = $runner->run();
            foreach ($results as $res) {
                $statusStr = ($res['status'] ?? false) ? 'SUCCESS' : 'FAILED';
                $output->writeln(sprintf(
                    '  [CRON] Job \'%s\' (ID: %d) completed with %s in %d ms.',
                    (string) ($res['name'] ?? 'unknown'),
                    (int) ($res['job_id'] ?? 0),
                    $statusStr,
                    (int) ($res['duration_ms'] ?? 0)
                ));
            }
        } catch (Exception $e) {
            $output->writeln(sprintf('<error>CRON execution failed: %s</error>', $e->getMessage()));
            return Command::FAILURE;
        }

        $output->writeln('<info>Cron execution cycle completed.</info>');

        return Command::SUCCESS;
    }

    /**
     * Resolves or instantiates default CronRunner from application configuration.
     */
    private function resolveRunner(OutputInterface $output): ?CronRunner
    {
        if ($this->cronRunner !== null) {
            return $this->cronRunner;
        }

        try {
            $dbConfig = InstallerConfigLoader::load();
            $dbParams = is_array($dbConfig['db'] ?? null) ? $dbConfig['db'] : [];
            $prefix = (string) ($dbParams['table_prefix'] ?? $dbParams['prefix']
                ?? (new TierPrefixResolver())->resolvePrefix());

            $router = new MultiDbRouter(['default' => $dbParams]);
            $pdo = $router->getConnection('default');
            $tier = AppTier::requireFromPrefix($prefix);
            $container = $this->container ?? ($this->basePath !== null
                ? CliTierContainerFactory::create($this->basePath, $tier, $pdo)
                : null);

            return new CronRunner($pdo, $prefix, null, null, $container);
        } catch (Exception|\ValueError $e) {
            $output->writeln(sprintf('<error>CRON runner initialization failed: %s</error>', $e->getMessage()));
            return null;
        }
    }
}
