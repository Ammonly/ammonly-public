<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Presentation\Cli;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\ClusterAwareTierApiClient;
use App\Core\Api\Client\ClusterTierClientRuntimeRegistry;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Asr\Application\DTO\TinyAsrPackInstallDto;
use App\Core\Asr\Application\Service\TinyAsrManagementService;
use App\Core\Asr\Application\Service\TinyAsrPackStorageService;
use App\Core\Asr\Application\Service\TinyAsrTierDistributionService;
use App\Core\Asr\Domain\Exception\TinyAsrException;
use App\Core\Asr\Infrastructure\Repository\SqlTinyAsrIntegrationRepository;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Security\Cryptography\ActorTokenRuntimeFactory;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI provisioner for downloading, verifying (`SHA-256`), activating, and distributing
 * TinyASR local voice-to-text language packs (`php bin/yii asr:provision --languages=pl,en --activate`).
 *
 * @package App\Core\Asr\Presentation\Cli
 */
#[AsCommand(
    name: 'asr:provision',
    description: 'Downloads, SHA-256 verifies, activates, and distributes TinyASR voice packs across tiers.'
)]
final class TinyAsrProvisionConsoleCommand extends Command
{
    public function __construct(
        private readonly string $rootDir,
        private readonly ?PDO $pdo = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('languages', 'l', InputOption::VALUE_REQUIRED, 'Comma-separated language codes', 'pl,en')
            ->addOption('tier', 't', InputOption::VALUE_REQUIRED, 'Target local tier slug (defaults to active tier)')
            ->addOption('activate', null, InputOption::VALUE_NONE, 'Set TinyASR integration status to active')
            ->addOption('sync-tiers', null, InputOption::VALUE_NONE, 'Distribute config and packs to workload tiers')
            ->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'Optional host cache directory for packs');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $tier = $this->resolveTargetTier($input, $pdo);
        $service = $pdo !== null ? $this->buildService($pdo, $input, $tier) : null;
        $record = $service?->findDefaultDriverRecord($tier);
        if ($service === null || $record === null) {
            $msg = $pdo === null
                ? 'Database connection is not configured.'
                : sprintf('TinyASR integration record (#80) not found in %s database.', $tier->value);
            $output->writeln('<error>' . $msg . '</error>');

            return Command::FAILURE;
        }

        $rawLangs = (string) $input->getOption('languages');
        $languages = array_values(array_filter(array_map('trim', explode(',', strtolower($rawLangs)))));

        try {
            $result = $service->installLanguages($tier, (int) $record['id'], new TinyAsrPackInstallDto(
                languages:    $languages,
                autoActivate: (bool) $input->getOption('activate'),
                syncTiers:    (bool) $input->getOption('sync-tiers') && $tier->isControlPlane(),
            ));
        } catch (TinyAsrException $e) {
            $output->writeln(sprintf('<error>[%s] %s</error>', $e->errorCode, $e->getMessage()));

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '<info>TinyASR provisioned [%s]: status=%s, languages=%s, packs=%d</info>',
            $tier->value,
            (string) $result['status'],
            implode(',', (array) $result['enabled_languages']),
            count((array) $result['installed_packs'])
        ));

        return Command::SUCCESS;
    }

    private function resolveTargetTier(InputInterface $input, ?PDO $pdo): AppTier
    {
        $opt = $input->getOption('tier');
        if (is_string($opt) && trim($opt) !== '') {
            return AppTier::tryFromProfile(trim($opt)) ?? AppTier::panel();
        }

        return $this->pdo !== null
            ? AppTier::panel()
            : (new TierPrefixResolver(pdo: $pdo))->resolveTier();
    }

    private function buildService(PDO $pdo, InputInterface $input, AppTier $tier): TinyAsrManagementService
    {
        $cacheDirOpt = $input->getOption('cache-dir');
        $cacheDir = is_string($cacheDirOpt) && trim($cacheDirOpt) !== '' ? trim($cacheDirOpt) : null;
        $repo = new SqlTinyAsrIntegrationRepository($pdo);
        $storage = new TinyAsrPackStorageService($this->rootDir, $cacheDir);
        $s2sClient = ((bool) $input->getOption('sync-tiers') && $tier->isControlPlane())
            ? $this->resolveCliClusterClient($tier)
            : null;

        return new TinyAsrManagementService(
            $repo,
            $storage,
            new TinyAsrTierDistributionService($repo, $storage, $s2sClient)
        );
    }

    private function resolveCliClusterClient(AppTier $localTier): TierApiClientInterface
    {
        return ClusterTierClientRuntimeRegistry::get() ?? new ClusterAwareTierApiClient(
            localTier:       $localTier,
            localClient:     null,
            topologyService: new TierTopologyService(),
            peerKeyStore:    new ClusterPeerKeyStore($this->rootDir),
            fallbackSigner:  new TierCryptographicSigner(),
            basePath:        $this->rootDir,
            actorSigner:     ActorTokenRuntimeFactory::createForTier($localTier, $this->rootDir),
        );
    }
}
