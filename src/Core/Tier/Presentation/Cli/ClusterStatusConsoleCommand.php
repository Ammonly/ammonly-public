<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Presentation\Cli;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\TopologyManifestWriter;
use App\Core\Tier\Application\Service\ClusterPairingService;
use App\Core\Tier\Application\Service\NodeClusterIdentityService;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Displays cluster topology, local node fingerprint, TLS certificate expiration,
 * and live heartbeat status across configured tiers (`php bin/yii cluster:status` / `./install.sh --status`).
 *
 * @package App\Core\Tier\Presentation\Cli
 */
final class ClusterStatusConsoleCommand extends Command
{
    private const string BANNER_RULE = '==============================================================================';

    public function __construct(
        private readonly string $basePath,
        private readonly ?ClusterPairingService $pairingService = null,
        private readonly ?NodeClusterIdentityService $identityService = null,
    ) {
        parent::__construct('cluster:status');
    }

    protected function configure(): void
    {
        $this->setDescription('Displays local node cryptographic identity, TLS expiry, and cluster tier health.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output machine-readable JSON diagnostic summary.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $asJson = (bool) $input->getOption('json');
        $report = $this->renderStatusReport($asJson);
        $output->write($report['output']);

        return $report['exitCode'];
    }

    /**
     * Collects and formats cluster diagnostic state for CLI (`bin/yii cluster:status` or `bin/install --status`).
     *
     * @return array{exitCode: int, output: string, snapshot: array<string, mixed>}
     */
    public function renderStatusReport(bool $asJson = false): array
    {
        $manifest = TopologyManifestWriter::load($this->basePath) ?? [];
        $identity = ($this->identityService ?? new NodeClusterIdentityService($this->basePath))->ensureIdentity();
        $tlsInfo = $this->inspectTlsCertificate($manifest);
        $tiers = $this->probeTiers($manifest);

        $snapshot = [
            'topology_mode'    => (string) ($manifest['mode'] ?? 'single-server'),
            'runtime_mode'     => (string) ($manifest['runtime'] ?? 'native'),
            'routing_mode'     => (string) ($manifest['routing'] ?? 'paths'),
            'enabled_tiers'    => is_array($manifest['enabled_tiers'] ?? null) ? $manifest['enabled_tiers'] : [],
            'node_uuid'        => $identity['node_uuid'],
            'node_fingerprint' => $identity['fingerprint'],
            'tls'              => $tlsInfo,
            'tiers'            => $tiers,
        ];

        if ($asJson) {
            $json = (string) json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            return ['exitCode' => Command::SUCCESS, 'output' => $json, 'snapshot' => $snapshot];
        }

        return [
            'exitCode' => Command::SUCCESS,
            'output'   => $this->formatHumanTable($snapshot),
            'snapshot' => $snapshot,
        ];
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array{mode: string, cert_path: string|null, expires_at: string|null, days_remaining: int|null}
     */
    private function inspectTlsCertificate(array $manifest): array
    {
        $mode = (string) ($manifest['tls_mode'] ?? 'unconfigured');
        $candidates = [
            rtrim($this->basePath, '/\\') . '/storage/tls/fullchain.pem',
            '/etc/letsencrypt/live/ammonly/fullchain.pem',
        ];
        foreach ($candidates as $path) {
            if (!is_file($path) || is_link($path) || !is_readable($path)) {
                continue;
            }
            $rawCert = file_get_contents($path);
            $parsed = is_string($rawCert) && $rawCert !== '' ? openssl_x509_parse($rawCert) : false;
            if (is_array($parsed) && isset($parsed['validTo_time_t'])) {
                $expTs = (int) $parsed['validTo_time_t'];
                return [
                    'mode'           => $mode,
                    'cert_path'      => $path,
                    'expires_at'     => gmdate('Y-m-d H:i:s', $expTs) . ' UTC',
                    'days_remaining' => (int) floor(($expTs - time()) / 86400),
                ];
            }
        }

        return ['mode' => $mode, 'cert_path' => null, 'expires_at' => null, 'days_remaining' => null];
    }

    /**
     * @param array<string, mixed> $manifest
     * @return list<array<string, mixed>>
     */
    private function probeTiers(array $manifest): array
    {
        $enabled = is_array($manifest['enabled_tiers'] ?? null) ? $manifest['enabled_tiers'] : ['panel'];
        $hasPanel = in_array('panel', $enabled, true) || $this->pairingService !== null;
        if (!$hasPanel) {
            $out = [];
            foreach ($enabled as $tierCode) {
                $out[] = [
                    'tier_id'    => 0,
                    'tier'       => (string) $tierCode,
                    'mode'       => 'standalone',
                    'status'     => 'local_standalone',
                    'reachable'  => true,
                    'latency_ms' => 0,
                ];
            }
            return $out;
        }

        try {
            $service = $this->pairingService ?? new ClusterPairingService(null, $this->basePath);
            $probes = [];
            foreach (AppTier::cases() as $registeredTier) {
                $probes[] = $service->pingNode($registeredTier->tierId());
            }
            return $probes;
        } catch (Exception $e) {
            return [[
                'tier_id'    => 1,
                'tier'       => 'panel',
                'mode'       => 'local',
                'status'     => 'db_unavailable',
                'reachable'  => false,
                'latency_ms' => 0,
                'error'      => $e->getMessage(),
            ]];
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function formatHumanTable(array $snapshot): string
    {
        /** @var array{mode: string, expires_at: string|null, days_remaining: int|null} $tls */
        $tls = $snapshot['tls'];
        $tlsSummary = $tls['expires_at'] !== null
            ? sprintf('%s (expires %s, %dd left)', $tls['mode'], $tls['expires_at'], (int) $tls['days_remaining'])
            : $tls['mode'];

        $lines = [
            '',
            self::BANNER_RULE,
            '  Ammonly Cluster & Node Topology Status',
            self::BANNER_RULE,
            '  Topology / Runtime: ' . $snapshot['topology_mode'] . ' / ' . $snapshot['runtime_mode'],
            '  Node UUID:          ' . $snapshot['node_uuid'],
            '  Node Fingerprint:   ' . $snapshot['node_fingerprint'],
            '  TLS Certificate:    ' . $tlsSummary,
            '------------------------------------------------------------------------------',
            sprintf('  %-6s %-12s %-12s %-16s %s', 'ID', 'TIER', 'MODE', 'STATUS', 'LATENCY'),
            '------------------------------------------------------------------------------',
        ];

        /** @var list<array<string, mixed>> $tiers */
        $tiers = $snapshot['tiers'];
        foreach ($tiers as $row) {
            $lines[] = sprintf(
                '  #%-5d %-12s %-12s %-16s %d ms',
                (int) ($row['tier_id'] ?? 0),
                (string) ($row['tier'] ?? '-'),
                (string) ($row['mode'] ?? '-'),
                (string) ($row['status'] ?? '-'),
                (int) ($row['latency_ms'] ?? 0)
            );
        }
        $lines[] = self::BANNER_RULE;

        return implode("\n", $lines) . "\n";
    }
}
