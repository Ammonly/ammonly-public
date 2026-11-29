<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Installer\Service\TierPhysicalTableSynchronizer;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Infrastructure\Repository\SqlSystemPatchRepository;
use App\Core\Updater\Security\KeyRing\JsonFileKeyRing;
use App\Core\Updater\Service\DeclarativeSchemaSynchronizer;
use App\Core\Updater\Service\HotfixManagerService;
use App\Core\Updater\Service\PostUpdateFinalizerService;
use App\Core\Updater\Service\RemotePatchFetcherService;
use Exception;
use PDO;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console command for installing and listing forward-only versionless manual hotfix packages (ZIP or HTTPS URL).
 *
 * @package App\Core\Updater\Command
 */
final class SystemHotfixConsoleCommand extends Command
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly ?HotfixManagerService $hotfixManager = null,
        private readonly ?RemotePatchFetcherService $remoteFetcher = null,
        private readonly ?PDO $pdo = null,
    ) {
        parent::__construct('system:hotfix');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Applies or lists forward-only versionless manual hotfixes via ZIP file or HTTPS link.')
            ->addArgument('target', InputArgument::OPTIONAL, 'Local .zip path or https:// URL to hotfix archive', '')
            ->addOption(
                'profile',
                'p',
                InputOption::VALUE_REQUIRED,
                'Target tier (panel, helpdesk, crm, shop)',
                'panel'
            )
            ->addOption('sha256', null, InputOption::VALUE_REQUIRED, 'Optional expected SHA-256 for URL fetch', '')
            ->addOption('list', 'l', InputOption::VALUE_NONE, 'List installed manual hotfixes on the target tier')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Execute without interactive confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rawProfile = strtolower(trim((string) $input->getOption('profile')));
        $tier = AppTier::tryFromProfile($rawProfile) ?? AppTier::from('panel');

        if ((bool) $input->getOption('list')) {
            return $this->executeList($io, $tier);
        }

        return $this->executeTargetArg($input, $io, $tier);
    }

    private function executeTargetArg(InputInterface $input, SymfonyStyle $io, AppTier $tier): int
    {
        $target = trim((string) $input->getArgument('target'));
        if ($target === '') {
            $io->error('Missing hotfix .zip file path or https:// URL argument.');

            return Command::FAILURE;
        }

        return $this->executeApply(
            $io,
            $tier,
            $target,
            trim((string) $input->getOption('sha256')),
            (bool) $input->getOption('force')
        );
    }

    private function executeList(SymfonyStyle $io, AppTier $tier): int
    {
        $pdo = $this->resolveEffectivePdo();
        if ($pdo === null) {
            $io->error('Active database connection is required to list hotfix records.');

            return Command::FAILURE;
        }
        $repo = new SqlSystemPatchRepository($pdo, $tier->prefix());
        $page = $repo->listPatches(1, 50);
        if ($page['items'] === []) {
            $io->info(sprintf('No manual hotfixes installed on tier "%s".', $tier->value));

            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($page['items'] as $item) {
            $rows[] = [
                (string) $item->id,
                $item->patchId,
                $item->status,
                $item->appliedOnVersion !== null ? 'v' . $item->appliedOnVersion : '—',
                sprintf('+%d / -%d', $item->filesUpdated, $item->filesDeleted),
                $item->installedAt,
            ];
        }
        $io->table(['ID', 'Patch ID', 'Status', 'Base Version', 'Files', 'Installed At'], $rows);

        return Command::SUCCESS;
    }

    private function executeApply(
        SymfonyStyle $io,
        AppTier $tier,
        string $target,
        string $expectedSha256,
        bool $force,
    ): int {
        $tempDownloaded = null;
        $exitCode = Command::SUCCESS;
        try {
            [$zipPath, $sourceType, $sourceRef, $tempDownloaded] = $this->prepareZipSource(
                $io,
                $target,
                $expectedSha256
            );
            $prompt = sprintf('Apply hotfix to tier "%s" without bumping version?', $tier->value);
            if (!$force && !$io->confirm($prompt, true)) {
                $io->warning('Hotfix installation cancelled.');
            } else {
                $this->runHotfixManagerApply($io, $tier, $zipPath, $sourceType, $sourceRef);
            }
        } catch (Exception $e) {
            $io->error(['Hotfix installation failed!', $e->getMessage()]);
            $exitCode = Command::FAILURE;
        } finally {
            if ($tempDownloaded !== null && is_file($tempDownloaded)) {
                @unlink($tempDownloaded);
            }
        }

        return $exitCode;
    }

    /** @return array{0: string, 1: string, 2: string, 3: ?string} */
    private function prepareZipSource(SymfonyStyle $io, string $target, string $expectedSha256): array
    {
        if (preg_match('#\Ahttps?://#i', $target) === 1) {
            $io->writeln(sprintf('Downloading remote hotfix over SSRF-pinned HTTPS: <info>%s</info>', $target));
            $fetcher = $this->remoteFetcher ?? new RemotePatchFetcherService($this->projectRoot);
            $fetched = $fetcher->fetchToTempArchive($target, $expectedSha256 !== '' ? $expectedSha256 : null);

            return [$fetched['temp_path'], 'cli_url', $fetched['sanitized_url'], $fetched['temp_path']];
        }

        $zipPath = $this->resolveLocalPath($target);
        if (!is_file($zipPath)) {
            throw new UpdaterException(sprintf('Hotfix package file not found: %s', $zipPath));
        }

        return [$zipPath, 'cli_zip', basename($zipPath), null];
    }

    private function runHotfixManagerApply(
        SymfonyStyle $io,
        AppTier $tier,
        string $zipPath,
        string $sourceType,
        string $sourceRef,
    ): void {
        $manager = $this->hotfixManager ?? $this->createDefaultHotfixManager($tier);
        $result = $manager->applyHotfixArchive(
            $zipPath,
            [
                'source_type'      => $sourceType,
                'source_reference' => $sourceRef,
                'applied_by'       => 'cli:system:hotfix',
                'target_tier'      => $tier->value,
            ],
            static function (string $step, string $msg) use ($io): void {
                $io->writeln(sprintf('  <comment>[%s]</comment> %s', $step, $msg));
            }
        );

        $io->success([
            sprintf('Hotfix %s applied on tier "%s"!', $result['patch_id'], $tier->value),
            sprintf('System version unchanged: v%s', $result['system_version']),
            sprintf('Files updated: %d | Explicit deletes: %d', $result['files_updated'], $result['files_deleted']),
        ]);
    }

    private function createDefaultHotfixManager(AppTier $tier): HotfixManagerService
    {
        $keyRingPath = $this->projectRoot . '/config/updater/keyring.json';
        if (!is_file($keyRingPath) || !is_readable($keyRingPath)) {
            throw new UpdaterException(sprintf('Updater keyring file not found or unreadable: %s', $keyRingPath));
        }
        $keyRingData = json_decode((string) file_get_contents($keyRingPath), true);
        if (!is_array($keyRingData)) {
            throw new UpdaterException(sprintf('Invalid JSON in updater keyring file: %s', $keyRingPath));
        }
        $keyRing = JsonFileKeyRing::fromArray($keyRingData);
        if ($keyRing->getAllKeys() === []) {
            throw new UpdaterException('Updater keyring contains no trusted cryptographic keys.');
        }

        $pdo = $this->resolveEffectivePdo();
        $finalizer = $pdo !== null
            ? new PostUpdateFinalizerService(
                $this->projectRoot,
                $pdo,
                new DeclarativeSchemaSynchronizer($pdo, $this->projectRoot),
                new TierPhysicalTableSynchronizer(),
                true,
                $tier->value
            )
            : null;

        return new HotfixManagerService(
            projectRoot: $this->projectRoot,
            keyRing: $keyRing,
            pdo: $pdo,
            postUpdateFinalizer: $finalizer,
            targetTier: $tier
        );
    }

    private function resolveEffectivePdo(): ?PDO
    {
        return FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo)
            ?? FallbackPdoResolver::resolveDefaultConnection();
    }

    private function resolveLocalPath(string $arg): string
    {
        return (str_starts_with($arg, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $arg) === 1)
            ? $arg
            : $this->projectRoot . '/' . ltrim($arg, '/\\');
    }
}
