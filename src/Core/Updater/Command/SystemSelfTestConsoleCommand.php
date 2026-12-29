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
                'Target tier (panel, workspace, cms)',
                'panel'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawProfile = strtolower(trim((string) $input->getOption('profile')));
        $tier = AppTier::tryFromProfile($rawProfile) ?? AppTier::controlPlane();
        $prevServerProfile = $_SERVER['AMMONLY_APP_PROFILE'] ?? null;
        $prevEnvProfile = $_ENV['AMMONLY_APP_PROFILE'] ?? null;
        $prevProcessEnv = getenv('AMMONLY_APP_PROFILE');

        if (!defined('AMMONLY_APP_PROFILE') && !defined('PHPUNIT_COMPOSER_INSTALL')) {
            define('AMMONLY_APP_PROFILE', $tier->value);
        }
        $_SERVER['AMMONLY_APP_PROFILE'] = $tier->value;
        $_ENV['AMMONLY_APP_PROFILE'] = $tier->value;
        putenv('AMMONLY_APP_PROFILE=' . $tier->value);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $themeTokensDir = rtrim($this->projectRoot, '/\\') . '/public/assets/theme-tokens';
        $hadThemeTokensDir = is_dir($themeTokensDir);
        $tierTokenPrefix = rtrim($tier->prefix(), '_') ?: ('t' . $tier->tierId());
        $probeTokenSlug = $tierTokenPrefix . '-1-00000000';
        $probeTokenFile = $themeTokensDir . '/' . $probeTokenSlug . '.css';
        $hadProbeTokenFile = is_file($probeTokenFile);

        try {
            $effectivePdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
            if ($effectivePdo !== null) {
                $effectivePdo->query('SELECT 1');
            }

            $app = new ApplicationBootstrap($this->projectRoot, $effectivePdo);
            $factory = new Psr17Factory();
            $loginProbePath = $tier->descriptor()->exposesGuestPlane() ? '/account/login' : '/login';
            $paths = [
                '/api/v1/guest/health',
                $loginProbePath,
                $loginProbePath . '?lang=en',
                '/assets/theme-tokens/' . $probeTokenSlug . '.css',
            ];
            if ($tier->isControlPlane()) {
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

            if ($effectivePdo !== null) {
                $this->warnIfCronQueueWorkerStale($effectivePdo, $tier, $output);
            }

            $output->writeln(sprintf('[SELF-TEST OK] Tier "%s" booted and passed all synthetic probes.', $tier->value));

            return Command::SUCCESS;
        } catch (Exception | Error $e) {
            $output->writeln('[SELF-TEST EXCEPTION] ' . $e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->cleanupThemeTokenProbeArtifact(
                $themeTokensDir,
                $probeTokenFile,
                $hadThemeTokensDir,
                $hadProbeTokenFile
            );
            $this->restoreProfileEnvironment($prevServerProfile, $prevEnvProfile, $prevProcessEnv);
            CentralErrorHandler::unregister();
        }
    }

    private function warnIfCronQueueWorkerStale(PDO $pdo, AppTier $tier, OutputInterface $output): void
    {
        $table = $tier->prefix() . 'mod_cron_records';
        try {
            $stmt = $pdo->prepare(
                "SELECT last_run_at FROM `{$table}` WHERE name = :name AND is_active = 1 LIMIT 1"
            );
            $stmt->execute([':name' => 'queue_worker']);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception) {
            return;
        }
        if (!is_array($row)) {
            return;
        }
        $lastRun = trim((string) ($row['last_run_at'] ?? ''));
        $lastTs = $lastRun !== '' ? strtotime($lastRun) : false;
        if ($lastTs === false || (time() - $lastTs) > 300) {
            $output->writeln(sprintf(
                '[SELF-TEST WARN] Cron task "queue_worker" on tier "%s" has not completed within the last 5 minutes '
                . '(last_run_at=%s). Verify bin/cron or ammonly_cron_%s is running.',
                $tier->value,
                $lastRun !== '' ? $lastRun : 'never',
                $tier->value
            ));
        }
    }

    private function cleanupThemeTokenProbeArtifact(
        string $themeTokensDir,
        string $probeTokenFile,
        bool $hadThemeTokensDir,
        bool $hadProbeTokenFile,
    ): void {
        set_error_handler(static fn(): bool => true);
        try {
            if (!$hadProbeTokenFile && !is_link($probeTokenFile) && is_file($probeTokenFile)) {
                unlink($probeTokenFile);
            }
            if (!$hadThemeTokensDir && !is_link($themeTokensDir) && is_dir($themeTokensDir)) {
                rmdir($themeTokensDir);
            }
        } finally {
            restore_error_handler();
        }
    }

    private function restoreProfileEnvironment(
        mixed $prevServerProfile,
        mixed $prevEnvProfile,
        string|false $prevProcessEnv,
    ): void {
        if ($prevServerProfile === null) {
            unset($_SERVER['AMMONLY_APP_PROFILE']);
        } else {
            $_SERVER['AMMONLY_APP_PROFILE'] = $prevServerProfile;
        }
        if ($prevEnvProfile === null) {
            unset($_ENV['AMMONLY_APP_PROFILE']);
        } else {
            $_ENV['AMMONLY_APP_PROFILE'] = $prevEnvProfile;
        }
        putenv($prevProcessEnv === false ? 'AMMONLY_APP_PROFILE' : 'AMMONLY_APP_PROFILE=' . $prevProcessEnv);
    }
}
