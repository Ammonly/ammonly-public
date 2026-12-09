<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Orchestrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Contract\ShellCommandRunnerInterface;
use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\Dto\InstallNodeSpecDto;
use App\Core\Installer\Infrastructure\NativeShellCommandRunner;
use App\Core\Installer\InstallerException;
use App\Core\Installer\Service\BlueprintPreflightValidator;
use App\Core\Installer\Service\InstallConfigFileLoader;
use App\Core\Installer\Service\InstallerFileSystemHelper;
use App\Core\Installer\Service\TopologyManifestWriter;
use App\Core\Installer\Wizard\ConsoleInstallWizard;
use App\Core\Tier\Application\Service\ClusterPairingService;
use App\Core\Tier\Application\Service\NodeClusterIdentityService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Infrastructure\Repository\SqlClusterTierRegistryRepository;
use Exception;
use PDO;

/**
 * High-level coordinator executing interactive Console Wizard, `--config` blueprint runs,
 * `--dry-run` preflight validation, Docker stack + volume sync, distributed SSH orchestration,
 * and Proxmox-style `--join-token` emission.
 */
final readonly class BlueprintInstallationCoordinator
{
    private const string HTTPS_PREFIX = 'https://';

    private InstallConfigFileLoader $configLoader;
    private TopologyManifestWriter $topologyWriter;
    private TlsCertificateProvisioner $tlsProvisioner;
    private DockerStackTemplateGenerator $dockerGenerator;
    private RemoteSshNodeProvisioner $sshProvisioner;
    private ShellCommandRunnerInterface $commandRunner;
    private DockerRuntimeVolumeSynchronizer $dockerSynchronizer;
    private BlueprintPreflightValidator $preflightValidator;

    public function __construct(
        private string $rootDir,
        ?ShellCommandRunnerInterface $commandRunner = null,
        ?BlueprintPreflightValidator $preflightValidator = null,
        ?InstallConfigFileLoader $configLoader = null,
        ?TlsCertificateProvisioner $tlsProvisioner = null,
        ?RemoteSshNodeProvisioner $sshProvisioner = null,
        ?DockerRuntimeVolumeSynchronizer $dockerSynchronizer = null,
    ) {
        $this->commandRunner = $commandRunner ?? new NativeShellCommandRunner();
        $this->configLoader = $configLoader ?? new InstallConfigFileLoader();
        $this->topologyWriter = new TopologyManifestWriter();
        $this->tlsProvisioner = $tlsProvisioner ?? new TlsCertificateProvisioner($this->rootDir, $this->commandRunner);
        $this->dockerGenerator = new DockerStackTemplateGenerator($this->rootDir);
        $this->sshProvisioner = $sshProvisioner ?? new RemoteSshNodeProvisioner(
            $this->rootDir, $this->commandRunner, $this->configLoader, $this->tlsProvisioner
        );
        $this->dockerSynchronizer = $dockerSynchronizer ?? new DockerRuntimeVolumeSynchronizer(
            $this->rootDir, $this->commandRunner
        );
        $this->preflightValidator = $preflightValidator ?? new BlueprintPreflightValidator(
            $this->rootDir, $this->sshProvisioner, $this->commandRunner
        );
    }

    /** @param array<string, mixed> $options */
    public function emitJoinToken(array $options): int
    {
        $manifest = TopologyManifestWriter::load($this->rootDir);
        $defaultTier = is_array($manifest['enabled_tiers'] ?? null) && $manifest['enabled_tiers'] !== []
            ? (string) $manifest['enabled_tiers'][0]
            : 'crm';
        $tierName = strtolower(trim((string) ($options['tier'] ?? ($options['p'] ?? $defaultTier))));
        $tier = AppTier::tryFromProfile($tierName);
        if ($tier === null || $tier === AppTier::from('panel')) {
            fwrite(STDERR, "Error: --join-token requires a non-panel tier ('crm', 'helpdesk', or 'shop').\n");
            return 1;
        }

        $domainMap = is_array($manifest['domains'] ?? null) ? $manifest['domains'] : [];
        $defaultUrl = isset($domainMap[$tier->value]) ? (self::HTTPS_PREFIX . $domainMap[$tier->value]) : '';
        $webUrl = trim((string) ($options['url'] ?? $defaultUrl));
        if ($webUrl === '') {
            fwrite(STDERR, "Error: Provide --url=https://<domain> when issuing a join token.\n");
            return 1;
        }

        $tlsFp = $this->resolveJoinTokenTlsFingerprint($options);
        $ttl = isset($options['ttl']) ? max(60, (int) $options['ttl']) : 3600;

        $dto = (new NodeClusterIdentityService($this->rootDir))
            ->issueJoinToken($tier, $webUrl, null, $ttl, $tlsFp ?: null);
        $encoded = $dto->encode();

        if (isset($options['raw'])) {
            echo $encoded . "\n";
        } else {
            echo "\n==============================================================================\n"
                . '  Ammonly Cluster Join Token [Tier: ' . strtoupper($tier->value) . "]\n"
                . "==============================================================================\n"
                . "  Node Fingerprint:  {$dto->fingerprint}\n"
                . ($dto->tlsCertFingerprint !== null ? "  TLS Fingerprint:   {$dto->tlsCertFingerprint}\n" : '')
                . '  Expires At (UTC):  ' . gmdate('Y-m-d H:i:s', $dto->expiresAt) . "\n\n"
                . "  Paste this token in Panel -> /panel/server/instances -> Pair Remote Tier:\n\n"
                . "  {$encoded}\n"
                . "==============================================================================\n\n";
        }

        return 0;
    }

    /** @param array<string, mixed> $options */
    private function resolveJoinTokenTlsFingerprint(array $options): ?string
    {
        if (isset($options['tls-fingerprint'])) {
            return (string) $options['tls-fingerprint'];
        }

        $fpFile = rtrim($this->rootDir, '/\\') . '/storage/cluster/node_cert_fingerprint.txt';

        return is_file($fpFile) ? trim((string) file_get_contents($fpFile)) : null;
    }

    /** @param array<string, mixed>                $cliOptions
     *  @param callable(array<string, mixed>): int $localInstallerCallback */
    public function executeBlueprintFlow(
        array $cliOptions, callable $localInstallerCallback,
        ?ConsoleInstallWizard $wizard = null, bool $allowContainerBridge = false,
    ): int {
        try {
            [$blueprint, $secretsMap] = $this->resolveBlueprintAndSecrets($cliOptions, $wizard);
            if (isset($cliOptions['export-config']) && is_string($cliOptions['export-config'])) {
                $this->configLoader->exportBlueprint($blueprint, $cliOptions['export-config']);
                echo "Exported installation configuration to: {$cliOptions['export-config']}\n";
            }
            if (isset($cliOptions['dry-run']) || isset($cliOptions['check'])) {
                $report = $this->preflightValidator->validate($blueprint, $secretsMap);
                echo $this->preflightValidator->formatReport($report, $blueprint);
                return $report['passed'] ? 0 : 1;
            }
            return $blueprint->topologyMode === InstallBlueprintDto::TOPOLOGY_DISTRIBUTED_SSH
                ? $this->runDistributedSshOrchestration($blueprint, $secretsMap)
                : $this->runLocalNodeInstallation(
                    $blueprint, $secretsMap, $cliOptions, $localInstallerCallback, $allowContainerBridge
                );
        } catch (Exception $e) {
            fwrite(STDERR, "\nBLUEPRINT INSTALLATION ERROR: " . $e->getMessage() . "\n");
            return 1;
        }
    }

    /**
     * @param array<string, mixed> $cliOptions
     * @return array{0: InstallBlueprintDto, 1: array<string, string>}
     */
    private function resolveBlueprintAndSecrets(array $cliOptions, ?ConsoleInstallWizard $wizard): array
    {
        $secretsPath = isset($cliOptions['secrets']) && is_string($cliOptions['secrets'])
            ? $cliOptions['secrets']
            : '';
        $secretsMap = $secretsPath !== '' ? $this->configLoader->loadSecretsEnvFile($secretsPath) : [];

        if (isset($cliOptions['config']) && is_string($cliOptions['config']) && $cliOptions['config'] !== '') {
            return [$this->configLoader->loadFromFile($cliOptions['config']), $secretsMap];
        }

        $result = ($wizard ?? new ConsoleInstallWizard())->runInteractive();
        if ($result['exportPath'] !== null) {
            $this->configLoader->exportBlueprint($result['blueprint'], $result['exportPath']);
            echo "Saved reusable configuration to: {$result['exportPath']}\n";
            if (!empty($result['secrets'])) {
                $secretsExport = $result['exportPath'] . '.secrets.env';
                $this->writeSecretsTemplate($secretsExport, $result['secrets']);
                echo "Saved protected secrets file (0600) to: {$secretsExport}\n";
            }
        }

        return [$result['blueprint'], array_merge($secretsMap, $result['secrets'])];
    }

    /**
     * @param array<string, string> $secretsMap @param array<string, mixed> $cliOptions
     * @param callable(array<string, mixed>): int $localInstallerCallback
     */
    private function runLocalNodeInstallation(
        InstallBlueprintDto $blueprint, array $secretsMap, array $cliOptions,
        callable $localInstallerCallback, bool $allowContainerBridge,
    ): int {
        $this->topologyWriter->write($this->rootDir, $blueprint);
        $tlsMeta = $this->tlsProvisioner->provision($blueprint);
        $adminPass = $this->configLoader->resolveSecret($blueprint->adminPasswordEnv, $secretsMap);
        $dbAdminPass = $this->configLoader->resolveSecret($blueprint->dbAdminPassEnv, $secretsMap);

        $stack = null;
        if ($blueprint->runtimeMode === InstallBlueprintDto::RUNTIME_DOCKER) {
            $stack = $this->dockerGenerator->generate($blueprint, $tlsMeta, $secretsMap);
            $dbAdminPass = $stack['env_vars']['MYSQL_ROOT_PASSWORD'] ?? $dbAdminPass;
            $this->runDockerCompose($stack['compose_path'], $stack['env_path'], ['build', '--pull']);
            $this->runDockerCompose($stack['compose_path'], $stack['env_path'], ['up', '-d', 'db_mysql']);
            $this->dockerSynchronizer->waitForMysqlReady($dbAdminPass);
        }

        $localOpts = $this->buildLocalInstallOptions($blueprint, $cliOptions, $adminPass, $dbAdminPass);
        $exitCode = ($stack !== null && $allowContainerBridge)
            ? $this->dockerSynchronizer->runSchemaInstall(
                $blueprint, $localOpts, $stack['compose_path'], $stack['env_path'], $localInstallerCallback
            )
            : $localInstallerCallback($localOpts);
        if ($exitCode !== 0) {
            return $exitCode;
        }
        if ($stack !== null) {
            $this->runDockerCompose($stack['compose_path'], $stack['env_path'], ['up', '-d', '--build']);
            $this->dockerSynchronizer->hydrateVolumesAndCron($blueprint);
            $this->dockerSynchronizer->verifyIngressSmokeHealth();
        }
        $this->finalizeStandaloneIdentityIfApplicable($blueprint, $tlsMeta);
        $cleanupScript = rtrim($this->rootDir, '/\\') . '/bin/post-install-cleanup.php';
        if (!empty($cliOptions['cleanup-installer']) && empty($cliOptions['no-cleanup']) && is_file($cleanupScript)) {
            $cleanupTargetDir = $this->rootDir;
            $_SERVER['AMMONLY_CLEANUP_TARGET_DIR'] = $cleanupTargetDir;
            require $cleanupScript;
        }

        return 0;
    }

    /** @param array<string, string> $secretsMap */
    private function runDistributedSshOrchestration(InstallBlueprintDto $blueprint, array $secretsMap): int
    {
        $sanIps = array_values(array_map(
            static fn(InstallNodeSpecDto $n): string => $n->hostIp,
            $blueprint->nodesByTier
        ));
        $caMeta = $blueprint->tlsMode === InstallBlueprintDto::TLS_CLUSTER_CA
            ? $this->tlsProvisioner->provision($blueprint, $sanIps)
            : ['ca_cert_path' => null];

        $caCertPath = is_string($caMeta['ca_cert_path'] ?? null) ? $caMeta['ca_cert_path'] : null;
        $remoteTokens = $this->sshProvisioner->provisionAllNodes($blueprint, $secretsMap, $caCertPath);

        $panelNode = $blueprint->nodesByTier['panel'] ?? null;
        if ($panelNode !== null && $this->isLocalAddress($panelNode->hostIp)) {
            $this->pairRemoteTiersOnLocalPanel($remoteTokens, $blueprint, $secretsMap);
        } elseif ($remoteTokens !== [] && $panelNode !== null) {
            $this->sshProvisioner->pairTokensOnRemotePanel(
                $panelNode, $remoteTokens, $secretsMap, $blueprint->runtimeMode
            );
        }

        echo "\nSUCCESS: Distributed cluster deployment and automatic tier pairing completed!\n";

        return 0;
    }

    /** @param array<string, mixed> $cliOptions @return array<string, mixed> */
    private function buildLocalInstallOptions(
        InstallBlueprintDto $blueprint, array $cliOptions, string $adminPass, string $dbAdminPass,
    ): array {
        $manifest = TopologyManifestWriter::load($this->rootDir) ?? [];
        $langs = isset($cliOptions['languages']) && is_string($cliOptions['languages'])
            ? $cliOptions['languages']
            : implode(',', $blueprint->languages);
        $tpls = isset($cliOptions['templates']) && is_string($cliOptions['templates'])
            ? $cliOptions['templates']
            : implode(',', $blueprint->templates);
        $opts = [
            'tiers' => implode(',', $blueprint->enabledTiers), 'topology' => $blueprint->topologyMode,
            'email' => $blueprint->adminEmail, 'pass' => $adminPass, 'host' => $blueprint->dbHost,
            'port' => $blueprint->dbPort, 'db' => $blueprint->dbName, 'db-admin-user' => $blueprint->dbAdminUser,
            'db-admin-pass' => $dbAdminPass, 'no-cleanup' => true, '_internal_resolved_secrets' => true,
            '_tier_urls' => TopologyManifestWriter::buildTierUrlsFromManifest($manifest),
        ];
        if ($langs !== '') {
            $opts['languages'] = $langs;
        }
        if ($tpls !== '') {
            $opts['templates'] = $tpls;
        }
        foreach (
            ['verbose', 'v', 'with-optional', 'o', 'without-optional', 'with-extensions', 'without-extensions'] as $flag
        ) {
            if (isset($cliOptions[$flag])) {
                $opts[$flag] = true;
            }
        }
        if (isset($cliOptions['force']) || isset($cliOptions['f'])) {
            $opts['force'] = true;
            $opts['_blueprint_override'] = true;
        }
        $isMulti = count($blueprint->enabledTiers) > 1;
        $opts[$isMulti ? 'default' : 'tier'] = $isMulti ? true : $blueprint->enabledTiers[0];

        return $opts;
    }

    /** @param list<string> $args */
    private function runDockerCompose(string $composePath, string $envPath, array $args): void
    {
        $cmd = array_merge(['docker', 'compose', '--env-file', $envPath, '-f', $composePath], $args);
        $res = $this->commandRunner->run($cmd, [], $this->rootDir);
        if ($res['exitCode'] !== 0) {
            throw new InstallerException('Failed to start Docker stack: ' . trim($res['stderr']));
        }
    }

    /** @param array<string, mixed> $tlsMeta */
    private function finalizeStandaloneIdentityIfApplicable(InstallBlueprintDto $blueprint, array $tlsMeta): void
    {
        if ($blueprint->topologyMode !== InstallBlueprintDto::TOPOLOGY_STANDALONE_NODE) {
            return;
        }
        $tierName = $blueprint->enabledTiers[0] ?? 'panel';
        if ($tierName === 'panel') {
            (new NodeClusterIdentityService($this->rootDir))->ensureIdentity();
            return;
        }
        $domain = $blueprint->tierDomains[$tierName] ?? $blueprint->baseDomain;
        $this->emitJoinToken([
            'tier' => $tierName, 'url' => self::HTTPS_PREFIX . $domain,
            'tls-fingerprint' => $tlsMeta['cert_fingerprint'] ?? null,
        ]);
    }

    /** @param array<string, string> $remoteTokens @param array<string, string> $secretsMap */
    private function pairRemoteTiersOnLocalPanel(
        array $remoteTokens, InstallBlueprintDto $blueprint, array $secretsMap,
    ): void {
        if ($remoteTokens === []) {
            return;
        }
        if ($blueprint->runtimeMode === InstallBlueprintDto::RUNTIME_DOCKER) {
            foreach ($remoteTokens as $tier => $token) {
                $cmd = [
                    'docker', 'exec', '-e', 'AMMONLY_JOIN_TOKEN',
                    'ammonly_panel', 'php', 'bin/yii', 'cluster:pair',
                ];
                $res = $this->commandRunner->run($cmd, ['AMMONLY_JOIN_TOKEN' => $token], $this->rootDir);
                if ($res['exitCode'] !== 0) {
                    throw new InstallerException(
                        sprintf("Local Docker Panel pairing failed for '%s': %s", $tier, trim($res['stderr']))
                    );
                }
            }
            return;
        }
        $dbPass = $this->configLoader->resolveSecret($blueprint->dbAdminPassEnv, $secretsMap);
        $dsn = "mysql:host={$blueprint->dbHost};port={$blueprint->dbPort};dbname={$blueprint->dbName};charset=utf8mb4";
        $pdo = new PDO($dsn, $blueprint->dbAdminUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $panelUrl = self::HTTPS_PREFIX . ($blueprint->tierDomains['panel'] ?? $blueprint->baseDomain);
        $pairing = new ClusterPairingService(
            new SqlClusterTierRegistryRepository($pdo), $this->rootDir, null, null, null, true, $panelUrl
        );
        foreach ($remoteTokens as $token) {
            $pairing->pairNode($token, null, 'production');
        }
    }

    /** @param array<string, string> $secrets */
    private function writeSecretsTemplate(string $path, array $secrets): void
    {
        $lines = ['# Generated by Ammonly Console Installer — Keep mode 0600'];
        foreach ($secrets as $key => $val) {
            if (preg_match('/\A[A-Z_][A-Z0-9_]{1,63}\z/', $key) !== 1) {
                throw new InstallerException(sprintf("Invalid secret key name '%s'.", $key));
            }
            if (preg_match('/[\r\n\0]/', $val) === 1) {
                throw new InstallerException(sprintf("Secret '%s' contains illegal newline or null characters.", $key));
            }
            $lines[] = "{$key}={$val}";
        }
        InstallerFileSystemHelper::writeSecretFile($path, implode("\n", $lines) . "\n", 0600);
    }

    private function isLocalAddress(string $host): bool
    {
        return in_array(strtolower(trim($host)), ['127.0.0.1', '::1', 'localhost'], true);
    }
}
