<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Presentation\Cli;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\ClusterPairingService;
use App\Core\Tier\Domain\Repository\ClusterTierRegistryRepositoryInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Pairs a standalone remote tier node on the Panel control plane via CLI using an `AMMONLY-JOIN-v1:...` token.
 *
 * @package App\Core\Tier\Presentation\Cli
 */
final class ClusterPairConsoleCommand extends Command
{
    public function __construct(
        private readonly string $basePath,
        private readonly ?ClusterPairingService $pairingService = null,
        private readonly ?ClusterTierRegistryRepositoryInterface $registryRepo = null,
    ) {
        parent::__construct('cluster:pair');
    }

    protected function configure(): void
    {
        $this->setDescription('Pairs a remote standalone tier node with Panel using an AMMONLY-JOIN-v1 token.')
            ->addOption(
                'token',
                null,
                InputOption::VALUE_OPTIONAL,
                'Deprecated: AMMONLY-JOIN-v1:... token (prefer AMMONLY_JOIN_TOKEN env var or interactive prompt).'
            )
            ->addOption('fingerprint', null, InputOption::VALUE_REQUIRED, 'Optional expected SHA256:... fingerprint.')
            ->addOption('env', null, InputOption::VALUE_REQUIRED, 'Target environment label.', 'production')
            ->addOption('panel-url', null, InputOption::VALUE_REQUIRED, 'Optional explicit Panel REST API base URL.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $token = $this->resolveJoinToken($input, $output);
        if ($token === '') {
            $output->writeln(
                '<error>Missing cluster join token. Set AMMONLY_JOIN_TOKEN, use interactive prompt, '
                . 'or pass --token.</error>'
            );

            return Command::FAILURE;
        }

        $fingerprint = trim((string) ($input->getOption('fingerprint') ?? ''));
        $env = trim((string) ($input->getOption('env') ?? 'production')) ?: 'production';
        $panelUrl = trim((string) ($input->getOption('panel-url') ?? ''));

        $service = $this->pairingService ?? new ClusterPairingService(
            $this->registryRepo,
            $this->basePath,
            null,
            null,
            null,
            true,
            $panelUrl
        );

        try {
            $dto = $service->pairNode($token, $fingerprint !== '' ? $fingerprint : null, $env);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $output->writeln('<error>Cluster Pairing Failed: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '<info>Successfully paired Tier #%d [%s] -> %s (Fingerprint: %s)</info>',
            $dto->tierId,
            $dto->code,
            $dto->webUrl,
            $dto->nodeFingerprint ?? 'verified'
        ));

        return Command::SUCCESS;
    }

    private function resolveJoinToken(InputInterface $input, OutputInterface $output): string
    {
        $rawEnvToken = $_ENV['AMMONLY_JOIN_TOKEN']
            ?? $_SERVER['AMMONLY_JOIN_TOKEN']
            ?? (getenv('AMMONLY_JOIN_TOKEN') ?: '');
        $envToken = is_string($rawEnvToken) ? trim($rawEnvToken) : '';

        $rawOptToken = $input->getOption('token');
        $optToken = is_string($rawOptToken) ? trim($rawOptToken) : '';
        if ($optToken !== '') {
            $output->writeln(
                '<comment>Warning: --token is deprecated and exposes secrets in process listings. '
                . 'Prefer AMMONLY_JOIN_TOKEN or interactive input.</comment>'
            );
        }

        $token = $envToken !== '' ? $envToken : $optToken;
        if ($token === '' && $input->isInteractive()) {
            $token = $this->promptHiddenJoinToken($input, $output);
        }

        return $token;
    }

    private function promptHiddenJoinToken(InputInterface $input, OutputInterface $output): string
    {
        try {
            $io = new SymfonyStyle($input, $output);
            $entered = $io->askHidden('Enter AMMONLY-JOIN-v1 cluster join token');

            return is_string($entered) ? trim($entered) : '';
        } catch (MissingInputException) {
            return '';
        }
    }
}
