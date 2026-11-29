<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\ApplicationBootstrap;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Error\CentralErrorHandler;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Middleware\MaintenanceModeMiddleware;
use Error;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Isolated CLI boot & synthetic HTTP health probe (`php bin/yii system:self-test --profile=<tier>`).
 *
 * Boots `ApplicationBootstrap` in a fresh PHP process and verifies that core endpoints respond `< 500`
 * before `UpdateManagerService` or `HotfixManagerService` commits an update and releases `maintenance.lock`.
 *
 * @package App\Core\Updater\Command
 */
final class SystemSelfTestConsoleCommand extends Command
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly ?PDO $pdo = null,
    ) {
        parent::__construct('system:self-test');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Boots ApplicationBootstrap and probes core endpoints in fresh memory before commit.')
            ->addOption(
                'profile',
                'p',
                InputOption::VALUE_REQUIRED,
                'Target tier (panel, helpdesk, crm, shop)',
                'panel'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawProfile = strtolower(trim((string) $input->getOption('profile')));
        $tier = AppTier::tryFromProfile($rawProfile) ?? AppTier::from('panel');

        try {
            $effectivePdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
            if ($effectivePdo !== null) {
                $effectivePdo->query('SELECT 1');
            }

            $app = new ApplicationBootstrap($this->projectRoot, $effectivePdo);
            $factory = new Psr17Factory();
            $paths = ['/api/v1/guest/health', '/login'];
            if ($tier->isPanel()) {
                $paths[] = '/api/v1/system/updates';
            }

            foreach ($paths as $probePath) {
                $req = $factory->createServerRequest('GET', $probePath)
                    ->withAttribute('tier', $tier)
                    ->withAttribute(MaintenanceModeMiddleware::SELF_TEST_ATTRIBUTE, true);
                $res = $app->handle($req);
                if ($res->getStatusCode() >= 500) {
                    $output->writeln(sprintf(
                        '[SELF-TEST FAIL] Probe "%s" on tier "%s" returned HTTP %d.',
                        $probePath,
                        $tier->value,
                        $res->getStatusCode()
                    ));

                    return Command::FAILURE;
                }
            }

            $output->writeln(sprintf('[SELF-TEST OK] Tier "%s" booted and passed all synthetic probes.', $tier->value));

            return Command::SUCCESS;
        } catch (Exception | Error $e) {
            $output->writeln('[SELF-TEST EXCEPTION] ' . $e->getMessage());

            return Command::FAILURE;
        } finally {
            CentralErrorHandler::unregister();
        }
    }
}
