<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Service\OfflineModeService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI control for per-tier or cluster-wide Offline Mode (`php bin/yii system:offline on|off|status`).
 *
 * Allows deployment scripts to hold clean HTTP 503 state across `system:update`,
 * Docker container recreation, and smoke-test verification with optional `--ttl` safety expiration.
 *
 * @package App\Core\Updater\Command
 */
final class SystemOfflineConsoleCommand extends Command
{
    private readonly OfflineModeService $offlineService;

    public function __construct(
        private readonly string $projectRoot,
        ?OfflineModeService $offlineService = null,
    ) {
        parent::__construct('system:offline');
        $this->offlineService = $offlineService ?? new OfflineModeService($this->projectRoot);
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Toggles or inspects administrative Offline Mode per tier or across all tiers.')
            ->addArgument('action', InputArgument::OPTIONAL, 'Action to execute: on, off, or status', 'status')
            ->addOption(
                'profile',
                'p',
                InputOption::VALUE_REQUIRED,
                'Target tier (panel, helpdesk, crm, shop, or all)',
                'all'
            )
            ->addOption('ttl', null, InputOption::VALUE_REQUIRED, 'Optional auto-expire TTL in seconds (e.g. 600)')
            ->addOption('retry-after', null, InputOption::VALUE_REQUIRED, 'HTTP Retry-After seconds', '120')
            ->addOption('message', 'm', InputOption::VALUE_REQUIRED, 'Optional custom offline message', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = strtolower(trim((string) $input->getArgument('action')));
        if (!in_array($action, ['on', 'off', 'status'], true)) {
            $output->writeln(sprintf(
                '[OFFLINE ERROR] Unsupported action "%s". Expected: on, off, or status.',
                $action
            ));

            return Command::FAILURE;
        }

        $tiers = $this->resolveTargetTiers((string) $input->getOption('profile'));
        if ($tiers === []) {
            $output->writeln('[OFFLINE ERROR] Invalid --profile value. Use panel, helpdesk, crm, shop, or all.');

            return Command::FAILURE;
        }

        return $this->applyActionToTiers($action, $tiers, $input, $output);
    }

    /**
     * @return list<AppTier>
     */
    private function resolveTargetTiers(string $rawProfile): array
    {
        $clean = strtolower(trim($rawProfile));
        if ($clean === '' || $clean === 'all') {
            return AppTier::cases();
        }

        $single = AppTier::tryFromProfile($clean);

        return $single !== null ? [$single] : [];
    }

    /**
     * @param list<AppTier> $tiers
     */
    private function applyActionToTiers(
        string $action,
        array $tiers,
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $rawTtl = $input->getOption('ttl');
        $ttl = ($rawTtl !== null && $rawTtl !== '') ? max(5, (int) $rawTtl) : null;
        $retryAfter = max(5, (int) $input->getOption('retry-after'));
        $message = trim((string) $input->getOption('message'));

        try {
            foreach ($tiers as $tier) {
                $state = match ($action) {
                    'on'     => $this->offlineService->enable($tier, $message, $retryAfter, $ttl),
                    'off'    => $this->offlineService->disable($tier),
                    default  => $this->offlineService->getStatus($tier),
                };
                $statusLabel = ($state['is_offline'] ?? false) === true ? 'OFFLINE' : 'ONLINE';
                $expSuffix = isset($state['expires_at']) && is_int($state['expires_at'])
                    ? ' (expires_at=' . $state['expires_at'] . ')'
                    : '';
                $output->writeln(sprintf(
                    '[%s] tier=%s retry_after=%ds%s',
                    $statusLabel,
                    $tier->value,
                    (int) $state['retry_after_seconds'],
                    $expSuffix
                ));
            }

            return Command::SUCCESS;
        } catch (UpdaterException $e) {
            $output->writeln('[OFFLINE ERROR] ' . $e->getMessage());

            return Command::FAILURE;
        }
    }
}
