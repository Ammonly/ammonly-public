<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Presentation\Cli;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Application\Service\NodeClusterIdentityService;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Generates or rotates a single-use Proxmox-style `AMMONLY-JOIN-v1:...` cluster pairing token
 * on a standalone tier node.
 *
 * @package App\Core\Tier\Presentation\Cli
 */
final class ClusterJoinTokenConsoleCommand extends Command
{
    private NodeClusterIdentityService $identityService;

    public function __construct(
        private readonly string $basePath,
        ?NodeClusterIdentityService $identityService = null,
    ) {
        parent::__construct('cluster:join-token');
        $this->identityService = $identityService ?? new NodeClusterIdentityService($this->basePath);
    }

    protected function configure(): void
    {
        $this->setDescription('Generates a single-use AMMONLY-JOIN-v1 token for pairing this tier node with Panel.')
            ->addOption('tier', 't', InputOption::VALUE_REQUIRED, 'Local tier profile (crm, helpdesk, shop).')
            ->addOption('url', 'u', InputOption::VALUE_REQUIRED, 'Public HTTPS URL of this tier node.')
            ->addOption('api-url', null, InputOption::VALUE_REQUIRED, 'Explicit REST API v1 base URL of this tier.')
            ->addOption('ttl', null, InputOption::VALUE_REQUIRED, 'Token validity in seconds (60..86400).', '3600')
            ->addOption('tls-fingerprint', null, InputOption::VALUE_REQUIRED, 'Optional TLS X.509 SHA-256 pin.')
            ->addOption('raw', null, InputOption::VALUE_NONE, 'Output only the raw AMMONLY-JOIN-v1 token string.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tier = $this->resolveLocalTier((string) ($input->getOption('tier') ?? ''));
        if ($tier === null || $tier->isControlPlane()) {
            $output->writeln('<error>A standalone non-panel tier (crm, helpdesk, or shop) is required.</error>');

            return Command::FAILURE;
        }

        $webUrl = $this->resolveWebUrl((string) ($input->getOption('url') ?? ''), $tier);
        $apiUrlOpt = trim((string) ($input->getOption('api-url') ?? ''));
        $ttl = max(60, min(86400, (int) ($input->getOption('ttl') ?? 3600)));
        $tlsFp = $this->resolveTlsFingerprint((string) ($input->getOption('tls-fingerprint') ?? ''));

        try {
            $dto = $this->identityService->issueJoinToken(
                $tier,
                $webUrl,
                $apiUrlOpt !== '' ? $apiUrlOpt : null,
                $ttl,
                $tlsFp
            );
            $encoded = $dto->encode();
        } catch (InvalidArgumentException | RuntimeException $e) {
            $output->writeln('<error>Join Token Error: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        if ((bool) $input->getOption('raw')) {
            $output->writeln($encoded);
        } else {
            $sep = $this->infoLine(str_repeat('=', 78));
            $output->writeln([
                '',
                $sep,
                $this->infoLine('  AMMONLY STANDALONE NODE — CLUSTER JOIN INFORMATION (SINGLE-USE)'),
                $sep,
                sprintf('  Tier Profile    : %s (Tier #%d)', $dto->tier->value, $dto->tier->tierId()),
                sprintf('  Node UUID       : %s', $dto->nodeUuid),
                sprintf('  Web Endpoint    : %s', $dto->webUrl),
                sprintf('  REST API Base   : %s', $dto->apiBaseUrl),
                sprintf('  Key Algorithm   : %s', $dto->algorithm),
                sprintf('  Fingerprint     : %s', $dto->fingerprint),
                sprintf('  TLS Pinning     : %s', $dto->tlsCertFingerprint ?? 'system CA trust store'),
                sprintf('  Expires At      : %s UTC', gmdate('Y-m-d H:i:s', $dto->expiresAt)),
                $this->infoLine(str_repeat('-', 78)),
                '  Paste the Join Token below into Panel -> /panel/server/instances -> Pair Remote Tier:',
                '',
                '  ' . $encoded,
                '',
                $sep,
            ]);
        }

        return Command::SUCCESS;
    }

    private function infoLine(string $content): string
    {
        return sprintf('<info>%s</info>', $content);
    }

    private function resolveLocalTier(string $explicit): ?AppTier
    {
        return $this->identityService->resolveDetectedLocalTier($explicit);
    }

    private function resolveWebUrl(string $explicit, AppTier $tier): string
    {
        if (trim($explicit) !== '') {
            return rtrim(trim($explicit), '/');
        }

        $topologyFile = rtrim($this->basePath, '/\\') . '/storage/topology.php';
        if (is_file($topologyFile)) {
            /** @var mixed $topo */
            $topo = include $topologyFile;
            $rawDomain = is_array($topo) && is_array($topo['domains'] ?? null)
                ? ($topo['domains'][$tier->value] ?? '')
                : '';
            $domain = is_string($rawDomain) ? trim($rawDomain) : '';
            if ($domain !== '') {
                return str_starts_with($domain, 'http') ? rtrim($domain, '/') : 'https://' . rtrim($domain, '/');
            }
        }

        $detected = rtrim(AppUrlResolver::resolveBaseUrl(null, false), '/');

        return ($detected !== '' ? $detected : 'https://localhost') . '/' . $tier->folderName();
    }

    private function resolveTlsFingerprint(string $explicit): ?string
    {
        if (trim($explicit) !== '') {
            return trim($explicit);
        }

        $fpFile = rtrim($this->basePath, '/\\') . '/storage/cluster/node_cert_fingerprint.txt';
        if (is_file($fpFile)) {
            $val = trim((string) file_get_contents($fpFile));

            return $val !== '' ? $val : null;
        }

        return null;
    }
}
