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
use App\Core\Installer\Security\SshHostKeyPinVerifier;
use App\Core\Installer\Service\InstallConfigFileLoader;
use App\Core\Installer\Service\InstallerFileSystemHelper;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Orchestrates distributed multi-server installations over SSH/SCP (`distributed-ssh` mode).
 */
final readonly class RemoteSshNodeProvisioner
{
    private const string SUDO_PREFIX = 'sudo ';
    private const string SECRET_EXT = '.secret';

    private ShellCommandRunnerInterface $commandRunner;
    private InstallConfigFileLoader $configLoader;
    private TlsCertificateProvisioner $tlsProvisioner;
    private SshHostKeyPinVerifier $hostKeyVerifier;

    public function __construct(
        private string $rootDir,
        ?ShellCommandRunnerInterface $commandRunner = null,
        ?InstallConfigFileLoader $configLoader = null,
        ?TlsCertificateProvisioner $tlsProvisioner = null,
        ?SshHostKeyPinVerifier $hostKeyVerifier = null,
    ) {
        $this->commandRunner = $commandRunner ?? new NativeShellCommandRunner();
        $this->configLoader = $configLoader ?? new InstallConfigFileLoader();
        $this->tlsProvisioner = $tlsProvisioner ?? new TlsCertificateProvisioner($this->rootDir, $this->commandRunner);
        $this->hostKeyVerifier = $hostKeyVerifier ?? new SshHostKeyPinVerifier($this->commandRunner);
    }

    /**
     * @param array<string, string> $secretsMap
     * @return array<string, string> Map of `<tier> => 'AMMONLY-JOIN-v1:...'` for remote non-panel nodes.
     */
    public function provisionAllNodes(
        InstallBlueprintDto $blueprint,
        array $secretsMap = [],
        ?string $clusterCaCertPath = null,
    ): array {
        [$archiveStageDir, $archivePath] = $this->createDistributionArchive();
        $joinTokens = [];
        try {
            foreach ($blueprint->enabledTiers as $tier) {
                $node = $blueprint->nodesByTier[$tier] ?? null;
                if (!$node instanceof InstallNodeSpecDto) {
                    throw new InstallerException(sprintf("Missing SSH node specification for tier '%s'.", $tier));
                }
                $this->verifySshConnectivity($node, $secretsMap);
                $this->prepareRemoteHost($node, $blueprint->configureFirewall, $secretsMap);
                $this->uploadAndInstallNode($node, $blueprint, $archivePath, $secretsMap, $clusterCaCertPath);
                if ($tier !== 'panel') {
                    $joinTokens[$tier] = $this->fetchRemoteJoinToken($node, $secretsMap);
                }
            }
        } finally {
            InstallerFileSystemHelper::removeDirectoryRecursive($archiveStageDir);
        }

        return $joinTokens;
    }

    /**
     * @param array<string, string> $remoteTokens
     * @param array<string, string> $secretsMap
     */
    public function pairTokensOnRemotePanel(
        InstallNodeSpecDto $panelNode,
        array $remoteTokens,
        array $secretsMap,
        string $runtimeMode = InstallBlueprintDto::RUNTIME_DOCKER,
    ): void {
        $sudo = $panelNode->useSudo && $panelNode->sshUser !== 'root' ? self::SUDO_PREFIX : '';
        foreach ($remoteTokens as $tier => $token) {
            $tierEnum = AppTier::tryFromProfile((string) $tier);
            if ($tierEnum === null) {
                throw new InstallerException(sprintf("Invalid tier key '%s' for remote token pairing.", $tier));
            }
            $safeTier = $tierEnum->profileName();
            $stageDir = InstallerFileSystemHelper::createPrivateTempDir('ammonly_jtok_');
            $tmpTok = $stageDir . '/join_token' . self::SECRET_EXT;
            try {
                InstallerFileSystemHelper::writeSecretFile($tmpTok, $token, 0600);
                $remoteTokFile = $panelNode->remoteInstallDir . '/.join_token_' . $safeTier . self::SECRET_EXT;
                $this->scpUpload($panelNode, $tmpTok, $remoteTokFile, $secretsMap);
            } finally {
                InstallerFileSystemHelper::removeDirectoryRecursive($stageDir);
            }
            $relTok = escapeshellarg('.join_token_' . $safeTier . self::SECRET_EXT);
            $pairExec = $runtimeMode === InstallBlueprintDto::RUNTIME_DOCKER
                ? "AMMONLY_JOIN_TOKEN=\"\$AMMONLY_TOK\" {$sudo}docker exec -e AMMONLY_JOIN_TOKEN "
                    . 'ammonly_panel php bin/yii cluster:pair'
                : "{$sudo}env AMMONLY_JOIN_TOKEN=\"\$AMMONLY_TOK\" php bin/yii cluster:pair";
            $remoteCmd = 'cd ' . escapeshellarg($panelNode->remoteInstallDir)
                . " && trap 'rm -f {$relTok}' EXIT && AMMONLY_TOK=\$(cat {$relTok}) && rm -f {$relTok} && "
                . $pairExec;
            $this->runRemoteOrFail($panelNode, $remoteCmd, $secretsMap, "pairing of tier '{$safeTier}' into Panel");
        }
    }

    /** @param array<string, string> $secretsMap */
    public function verifySshConnectivity(InstallNodeSpecDto $node, array $secretsMap): void
    {
        $res = $this->executeSshCommand($node, 'echo AMMONLY_SSH_OK', $secretsMap);
        if ($res['exitCode'] !== 0 || !str_contains($res['stdout'], 'AMMONLY_SSH_OK')) {
            $err = trim($res['stderr'] ?: $res['stdout']);
            $target = "{$node->sshUser}@{$node->hostIp}:{$node->sshPort}";
            throw new InstallerException("SSH connectivity check failed for tier '{$node->tier}' ({$target}): {$err}");
        }
    }

    /** @param array<string, string> $secretsMap */
    public function verifyRemoteSudo(InstallNodeSpecDto $node, array $secretsMap): void
    {
        $res = $this->executeSshCommand($node, 'sudo -n true', $secretsMap);
        if ($res['exitCode'] !== 0) {
            throw new InstallerException(
                sprintf("Passwordless sudo check failed on '%s' (%s).", $node->hostIp, $node->sshUser)
            );
        }
    }

    /** @param array<string, string> $secretsMap */
    private function prepareRemoteHost(InstallNodeSpecDto $node, bool $configureFirewall, array $secretsMap): void
    {
        $sudo = $node->useSudo && $node->sshUser !== 'root' ? self::SUDO_PREFIX : '';
        $steps = [
            "{$sudo}mkdir -p " . escapeshellarg($node->remoteInstallDir),
            "command -v docker >/dev/null 2>&1 || ({$sudo}apt-get update -qq && "
                . "{$sudo}apt-get install -y -qq docker.io docker-compose-v2 tar openssl)",
        ];
        if ($configureFirewall) {
            $steps[] = 'if command -v ufw >/dev/null 2>&1; then '
                . "{$sudo}ufw allow 22/tcp && {$sudo}ufw allow 80/tcp && {$sudo}ufw allow 443/tcp && "
                . "{$sudo}ufw --force enable; fi";
        }
        if ($node->sshUser !== 'root' && $node->useSudo) {
            $steps[] = "{$sudo}chown -R " . escapeshellarg($node->sshUser) . ' '
                . escapeshellarg($node->remoteInstallDir);
        }

        $this->runRemoteOrFail($node, implode(' && ', $steps), $secretsMap, 'host preparation');
    }

    /** @param array<string, string> $secretsMap */
    private function uploadAndInstallNode(
        InstallNodeSpecDto $node,
        InstallBlueprintDto $parentBlueprint,
        string $archivePath,
        array $secretsMap,
        ?string $caCertPath,
    ): void {
        $remoteDir = $node->remoteInstallDir;
        $this->scpUpload($node, $archivePath, $remoteDir . '/ammonly-bundle.tar.gz', $secretsMap);

        $extractCmd = 'cd ' . escapeshellarg($remoteDir)
            . ' && tar -xzf ammonly-bundle.tar.gz && rm -f ammonly-bundle.tar.gz'
            . ' && mkdir -p storage/cluster storage/tls storage/logs storage/cache storage/runtime';
        $this->runRemoteOrFail($node, $extractCmd, $secretsMap, 'archive extraction');

        $nodeTlsMode = $parentBlueprint->tlsMode;
        $nodeCertPath = $parentBlueprint->customCertPath;
        $nodeKeyPath = $parentBlueprint->customKeyPath;
        if ($parentBlueprint->tlsMode === InstallBlueprintDto::TLS_CLUSTER_CA) {
            $this->uploadSignedNodeLeafWithoutCaKey($node, $remoteDir, $secretsMap, $caCertPath);
            $nodeTlsMode = InstallBlueprintDto::TLS_CUSTOM_PEM;
            $nodeCertPath = 'storage/tls/node_uploaded.crt';
            $nodeKeyPath = 'storage/tls/node_uploaded.key';
        }

        $nodeBlueprint = new InstallBlueprintDto(
            InstallBlueprintDto::TOPOLOGY_STANDALONE_NODE, $parentBlueprint->runtimeMode, [$node->tier],
            InstallBlueprintDto::ROUTING_SUBDOMAINS, $parentBlueprint->baseDomain, [$node->tier => $node->domain],
            $nodeTlsMode, $parentBlueprint->tlsEmail, $nodeCertPath, $nodeKeyPath, false, [],
            $parentBlueprint->adminEmail, 'AMMONLY_ADMIN_PASS', $parentBlueprint->dbHost, $parentBlueprint->dbPort,
            $parentBlueprint->dbName, $parentBlueprint->dbAdminUser, 'AMMONLY_DB_ADMIN_PASS',
            $parentBlueprint->languages, $parentBlueprint->templates
        );

        $this->uploadNodeBlueprintAndSecrets($node, $parentBlueprint, $nodeBlueprint, $remoteDir, $secretsMap);

        $sudo = $node->useSudo && $node->sshUser !== 'root' ? self::SUDO_PREFIX : '';
        $cleanupTrap = "trap '{$sudo}rm -f .secrets.node.env storage/tls/node_uploaded.key' EXIT";
        $installCmd = 'cd ' . escapeshellarg($remoteDir)
            . " && {$cleanupTrap} && chmod +x install.sh && {$sudo}./install.sh --config=install.node.json "
            . '--secrets=.secrets.node.env --non-interactive --force';
        $this->runRemoteOrFail($node, $installCmd, $secretsMap, 'tier installation');
    }

    /** @param array<string, string> $secretsMap */
    private function uploadSignedNodeLeafWithoutCaKey(
        InstallNodeSpecDto $node,
        string $remoteDir,
        array $secretsMap,
        ?string $caCertPath,
    ): void {
        $bundle = $this->tlsProvisioner->issueNodeLeafFromClusterCa($node->domain, $node->hostIp);
        $stageDir = InstallerFileSystemHelper::createPrivateTempDir('ammonly_leaf_');
        $tmpCa = $stageDir . '/cluster_ca.crt';
        $tmpCert = $stageDir . '/node_uploaded.crt';
        $tmpKey = $stageDir . '/node_uploaded.key';

        try {
            $caContent = ($caCertPath !== null && is_file($caCertPath))
                ? InstallerFileSystemHelper::safeReadFile($caCertPath)
                : $bundle['ca_cert_pem'];
            InstallerFileSystemHelper::writeFile($tmpCa, $caContent, 0640);
            InstallerFileSystemHelper::writeFile($tmpCert, $bundle['cert_pem'] . $bundle['ca_cert_pem'], 0640);
            InstallerFileSystemHelper::writeSecretFile($tmpKey, $bundle['key_pem'], 0600);

            $this->scpUpload($node, $tmpCa, $remoteDir . '/storage/cluster/cluster_ca.crt', $secretsMap);
            $this->scpUpload($node, $tmpCert, $remoteDir . '/storage/tls/node_uploaded.crt', $secretsMap);
            $this->scpUpload($node, $tmpKey, $remoteDir . '/storage/tls/node_uploaded.key', $secretsMap);
        } finally {
            InstallerFileSystemHelper::removeDirectoryRecursive($stageDir);
        }
    }

    /** @param array<string, string> $secretsMap */
    private function uploadNodeBlueprintAndSecrets(
        InstallNodeSpecDto $node,
        InstallBlueprintDto $parentBlueprint,
        InstallBlueprintDto $nodeBlueprint,
        string $remoteDir,
        array $secretsMap,
    ): void {
        $stageDir = InstallerFileSystemHelper::createPrivateTempDir('ammonly_node_' . $node->tier . '_');
        $tmpConfig = $stageDir . '/install.node.json';
        $tmpSecrets = $stageDir . '/.secrets.node.env';

        try {
            $this->configLoader->exportBlueprint($nodeBlueprint, $tmpConfig);
            $adminPass = $this->configLoader->resolveSecret($parentBlueprint->adminPasswordEnv, $secretsMap);
            $dbPass = $this->configLoader->resolveSecret($parentBlueprint->dbAdminPassEnv, $secretsMap);
            $this->assertSafeSecretEnvValue($adminPass, 'AMMONLY_ADMIN_PASS');
            $this->assertSafeSecretEnvValue($dbPass, 'AMMONLY_DB_ADMIN_PASS');
            InstallerFileSystemHelper::writeSecretFile(
                $tmpSecrets,
                "AMMONLY_ADMIN_PASS={$adminPass}\nAMMONLY_DB_ADMIN_PASS={$dbPass}\n",
                0600
            );

            $this->scpUpload($node, $tmpConfig, $remoteDir . '/install.node.json', $secretsMap);
            $this->scpUpload($node, $tmpSecrets, $remoteDir . '/.secrets.node.env', $secretsMap);
        } finally {
            InstallerFileSystemHelper::removeDirectoryRecursive($stageDir);
        }
    }

    private function assertSafeSecretEnvValue(string $value, string $key): void
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InstallerException("Secret '{$key}' contains illegal newline or null characters.");
        }
    }

    /** @param array<string, string> $secretsMap */
    private function fetchRemoteJoinToken(InstallNodeSpecDto $node, array $secretsMap): string
    {
        $sudo = $node->useSudo && $node->sshUser !== 'root' ? self::SUDO_PREFIX : '';
        $remoteCmd = 'cd ' . escapeshellarg($node->remoteInstallDir)
            . " && {$sudo}./install.sh --join-token --tier=" . escapeshellarg($node->tier)
            . ' --url=' . escapeshellarg('https://' . $node->domain) . ' --raw';
        $res = $this->executeSshCommand($node, $remoteCmd, $secretsMap);
        $token = trim($res['stdout']);
        if ($res['exitCode'] !== 0 || !str_starts_with($token, 'AMMONLY-JOIN-v1:')) {
            $err = trim($res['stderr'] ?: $res['stdout']);
            throw new InstallerException(
                "Failed to retrieve Join Token from remote tier '{$node->tier}' ({$node->hostIp}): {$err}"
            );
        }

        return $token;
    }

    /** @return array{0: string, 1: string} `[stageDir, archivePath]` */
    private function createDistributionArchive(): array
    {
        $stageDir = InstallerFileSystemHelper::createPrivateTempDir('ammonly_dist_');
        $archivePath = $stageDir . '/ammonly-bundle.tar.gz';
        $cmd = [
            'tar', '-czf', $archivePath,
            '--exclude=.git', '--exclude=.agents', '--exclude=tests', '--exclude=extensions',
            '--exclude=.env*', '--exclude=*.secrets.env', '--exclude=*.key', '--exclude=*.pem',
            '--exclude=docker-compose.generated.yml', '--exclude=storage/*', '--exclude=config/settings/*', '.',
        ];
        $res = $this->commandRunner->run($cmd, [], $this->rootDir);
        if ($res['exitCode'] !== 0 || !is_file($archivePath)) {
            InstallerFileSystemHelper::removeDirectoryRecursive($stageDir);
            $err = trim($res['stderr'] ?: $res['stdout']);
            throw new InstallerException('Failed to create distribution bundle archive: ' . $err);
        }
        InstallerFileSystemHelper::safeChmod($archivePath, 0600);

        return [$stageDir, $archivePath];
    }

    /** @param array<string, string> $secretsMap */
    private function scpUpload(
        InstallNodeSpecDto $node, string $localFile, string $remotePath, array $secretsMap,
    ): void {
        [$prefix, $env] = $this->resolveSshPassPrefix($node, $secretsMap);
        $hostKeyCtx = $this->hostKeyVerifier->prepareHostKeyOptions($node);
        try {
            $cmd = array_merge($prefix, ['scp', '-p', '-P', (string) $node->sshPort], $hostKeyCtx['options']);
            if ($node->sshKeyPath !== null) {
                array_push($cmd, '-i', $node->sshKeyPath);
            }
            $scpHost = str_contains($node->hostIp, ':') ? '[' . $node->hostIp . ']' : $node->hostIp;
            array_push($cmd, '--', $localFile, $node->sshUser . '@' . $scpHost . ':' . $remotePath);
            $res = $this->commandRunner->run($cmd, $env);
        } finally {
            if ($hostKeyCtx['cleanupDir'] !== null) {
                InstallerFileSystemHelper::removeDirectoryRecursive($hostKeyCtx['cleanupDir']);
            }
        }
        if ($res['exitCode'] !== 0) {
            $err = trim($res['stderr'] ?: $res['stdout']);
            throw new InstallerException(sprintf("SCP transfer to '%s' failed: %s", $node->hostIp, $err));
        }
    }

    /** @param array<string, string> $secretsMap */
    private function runRemoteOrFail(
        InstallNodeSpecDto $node, string $remoteCommand, array $secretsMap, string $label,
    ): void {
        $res = $this->executeSshCommand($node, $remoteCommand, $secretsMap);
        if ($res['exitCode'] !== 0) {
            $err = trim($res['stderr'] ?: $res['stdout']);
            throw new InstallerException("Remote {$label} failed on '{$node->hostIp}' ({$node->tier}): {$err}");
        }
    }

    /** @param array<string, string> $secretsMap @return array{exitCode: int, stdout: string, stderr: string} */
    private function executeSshCommand(InstallNodeSpecDto $node, string $remoteCmd, array $secretsMap): array
    {
        [$prefix, $env] = $this->resolveSshPassPrefix($node, $secretsMap);
        $hostKeyCtx = $this->hostKeyVerifier->prepareHostKeyOptions($node);
        try {
            $cmd = array_merge($prefix, ['ssh', '-p', (string) $node->sshPort], $hostKeyCtx['options']);
            if ($node->sshKeyPath !== null) {
                array_push($cmd, '-i', $node->sshKeyPath);
            } else {
                array_push($cmd, '-o', 'BatchMode=' . ($prefix !== [] ? 'no' : 'yes'));
            }
            array_push($cmd, '--', $node->sshUser . '@' . $node->hostIp, $remoteCmd);

            return $this->commandRunner->run($cmd, $env);
        } finally {
            if ($hostKeyCtx['cleanupDir'] !== null) {
                InstallerFileSystemHelper::removeDirectoryRecursive($hostKeyCtx['cleanupDir']);
            }
        }
    }

    /** @param array<string, string> $secretsMap @return array{0: list<string>, 1: array<string, string>} */
    private function resolveSshPassPrefix(InstallNodeSpecDto $node, array $secretsMap): array
    {
        if ($node->sshPasswordEnv === null) {
            return [[], []];
        }
        $password = $this->configLoader->resolveSecret($node->sshPasswordEnv, $secretsMap);
        if ($password === '') {
            return [[], []];
        }

        return [['sshpass', '-e'], ['SSHPASS' => $password]];
    }
}
