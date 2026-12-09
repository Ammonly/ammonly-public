<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Orchestrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\{
    Contract\ShellCommandRunnerInterface, Dto\InstallBlueprintDto, Infrastructure\NativeShellCommandRunner,
    InstallerException, Service\DockerTierManifestResolver, Service\InstallerFileSystemHelper,
};
use App\Core\Updater\Service\DockerComposeStackReconciler;
use Closure;

/**
 * Synchronizes Docker MySQL readiness, host-to-container schema execution, tier-scoped settings volumes,
 * per-tier CRON schedules, Let's Encrypt auto-renewal hooks, and post-startup HTTP smoke checks.
 */
final readonly class DockerRuntimeVolumeSynchronizer
{
    private const array PANEL_CODE_DIRS = ['bin', 'profiles', 'public', 'resources', 'runtime', 'src', 'vendor'];

    private ShellCommandRunnerInterface $commandRunner;
    private TierContainerConfigScoper $configScoper;
    private DockerTierManifestResolver $tierResolver;
    private ?Closure $sleepCallback;
    private ?Closure $networkProbe;

    /**
     * @param (callable(int): void)|null    $sleepCallback Optional sleep override for unit tests.
     * @param (callable(string): bool)|null $networkProbe  Optional DNS/container reachability probe override.
     */
    public function __construct(
        private string $rootDir,
        ?ShellCommandRunnerInterface $commandRunner = null,
        ?callable $sleepCallback = null,
        ?callable $networkProbe = null,
        ?TierContainerConfigScoper $configScoper = null,
        ?DockerTierManifestResolver $tierResolver = null,
    ) {
        $this->commandRunner = $commandRunner ?? new NativeShellCommandRunner();
        $this->sleepCallback = $sleepCallback !== null ? Closure::fromCallable($sleepCallback) : null;
        $this->networkProbe = $networkProbe !== null ? Closure::fromCallable($networkProbe) : null;
        $this->configScoper = $configScoper ?? new TierContainerConfigScoper();
        $this->tierResolver = $tierResolver ?? new DockerTierManifestResolver($this->rootDir);
    }

    /** Polls `ammonly_mysql` until InnoDB accepts authenticated connections. */
    public function waitForMysqlReady(string $rootPassword, int $maxAttempts = 25): void
    {
        $attempts = max(1, $maxAttempts);
        $probeCmd = '(command -v mariadb-admin >/dev/null 2>&1 '
            . '&& exec mariadb-admin ping -h 127.0.0.1 -uroot --silent) '
            . '|| exec mysqladmin ping -h 127.0.0.1 -uroot --silent';
        for ($i = 1; $i <= $attempts; $i++) {
            $res = $this->commandRunner->run(
                ['docker', 'exec', '-e', 'MYSQL_PWD', 'ammonly_mysql', 'sh', '-c', $probeCmd],
                ['MYSQL_PWD' => $rootPassword],
                $this->rootDir
            );
            if ($res['exitCode'] === 0) {
                return;
            }
            if ($i < $attempts) {
                $this->pauseSeconds(1);
            }
        }

        throw new InstallerException('Docker MariaDB container (ammonly_mysql) did not become ready within timeout.');
    }

    /**
     * Executes database installation either directly (when `db_mysql` is reachable) or inside the Docker network.
     *
     * @param array<string, mixed>                $localOpts
     * @param callable(array<string, mixed>): int $directCallback
     */
    public function runSchemaInstall(
        InstallBlueprintDto $blueprint,
        array $localOpts,
        string $composePath,
        string $envPath,
        callable $directCallback,
    ): int {
        if ($this->canResolveDbHostDirectly($blueprint->dbHost)) {
            return $directCallback($localOpts);
        }

        $rootClean = rtrim($this->rootDir, '/\\');
        InstallerFileSystemHelper::ensureDirectory($rootClean . '/config/settings', 0750);
        InstallerFileSystemHelper::ensureDirectory($rootClean . '/storage', 0755);
        InstallerFileSystemHelper::ensureDirectory($rootClean . '/storage/cluster', 0750);
        $primaryTier = DockerTierManifestResolver::assertSafeTierIdentifier($blueprint->enabledTiers[0] ?? 'panel');
        $fileEnv = DockerTierManifestResolver::parseEnvFile($envPath);
        $forwardedEnvKeys = $this->resolveSchemaInstallEnvKeys($blueprint, $fileEnv);

        $cliFlags = [
            'docker', 'compose', '--env-file', $envPath, '-f', $composePath,
            'run', '--build', '--rm', '--no-deps', '--user', 'root',
            '--cap-add', 'CHOWN', '--cap-add', 'DAC_OVERRIDE', '--cap-add', 'FOWNER',
            '-v', $rootClean . ':/var/www/html',
            '-v', $rootClean . '/config/settings:/var/www/html/config/settings',
            '-v', $rootClean . '/storage:/var/www/html/storage',
            '-v', $rootClean . '/storage/cluster:/var/www/html/storage/cluster',
            '-e', 'AMMONLY_ADMIN_PASS', '-e', 'AMMONLY_DB_ADMIN_PASS',
        ];
        foreach ($forwardedEnvKeys as $sqlEnvKey) {
            array_push($cliFlags, '-e', $sqlEnvKey);
        }
        $cliFlags = array_merge($cliFlags, [
            'app_' . $primaryTier, 'php', '/var/www/html/bin/install', '--blueprint',
            '--tiers=' . implode(',', $blueprint->enabledTiers),
            '--topology=' . $blueprint->topologyMode, '--email=' . $blueprint->adminEmail,
            '--host=' . $blueprint->dbHost, '--port=' . (string) $blueprint->dbPort,
            '--db=' . $blueprint->dbName, '--db-admin-user=' . $blueprint->dbAdminUser,
        ]);
        if (!empty($localOpts['force'])) {
            $cliFlags[] = '--force';
        }
        $cliFlags = array_merge($cliFlags, $this->buildOptionalSchemaFlags($blueprint, $localOpts));
        $cliFlags[] = count($blueprint->enabledTiers) > 1 ? '--default' : ('--tier=' . $primaryTier);

        $secretEnv = [
            'AMMONLY_ADMIN_PASS'    => (string) ($localOpts['pass'] ?? ''),
            'AMMONLY_DB_ADMIN_PASS' => (string) ($localOpts['db-admin-pass'] ?? ''),
        ];
        foreach ($forwardedEnvKeys as $sqlEnvKey) {
            $val = $fileEnv[$sqlEnvKey] ?? (string) ($_ENV[$sqlEnvKey] ?? (getenv($sqlEnvKey) ?: ''));
            if ($val !== '') {
                $secretEnv[$sqlEnvKey] = $val;
            }
        }

        $res = $this->commandRunner->run($cliFlags, $secretEnv, $this->rootDir);
        if ($res['stdout'] !== '') {
            echo $res['stdout'];
        }
        if ($res['exitCode'] !== 0 && $res['stderr'] !== '') {
            fwrite(STDERR, $res['stderr']);
        }

        return $res['exitCode'];
    }

    /** @param array<string, string> $fileEnv @return list<string> */
    private function resolveSchemaInstallEnvKeys(InstallBlueprintDto $blueprint, array $fileEnv): array
    {
        $keys = [DockerStackTemplateGenerator::SCHEMA_ADMIN_ENV_KEY => true];
        $knownTiers = array_values(array_unique([
            ...array_keys($this->tierResolver->discoverAll()),
            ...$blueprint->enabledTiers,
        ]));
        foreach ($knownTiers as $tier) {
            $keys[DockerStackTemplateGenerator::resolveSqlPassEnvKey($tier)] = true;
        }
        foreach (array_keys($fileEnv) as $envKey) {
            if (preg_match('/\A(?:SQL_PASS_|AMMONLY_EXT_)[A-Z0-9_]{1,48}\z/', $envKey) === 1) {
                $keys[$envKey] = true;
            }
        }

        return array_keys($keys);
    }

    /** @param array<string, mixed> $localOpts @return list<string> */
    private function buildOptionalSchemaFlags(InstallBlueprintDto $blueprint, array $localOpts): array
    {
        $flags = ['--no-cleanup'];
        foreach (['languages' => $blueprint->languages, 'templates' => $blueprint->templates] as $key => $defaults) {
            $val = trim((string) ($localOpts[$key] ?? implode(',', $defaults)));
            if ($val !== '') {
                $flags[] = "--{$key}={$val}";
            }
        }
        if (!empty($localOpts['verbose']) || !empty($localOpts['v'])) {
            $flags[] = '--verbose';
        }
        if (!empty($localOpts['with-optional']) || !empty($localOpts['o'])) {
            $flags[] = '--with-optional';
        }
        if (!empty($localOpts['with-extensions'])) {
            $flags[] = '--with-extensions';
        }
        if (!empty($localOpts['without-extensions'])) {
            $flags[] = '--without-extensions';
        }

        return $flags;
    }

    /** Distributes tier-scoped settings & cluster certs into Docker volumes, reloads FPM/Nginx, and registers CRON. */
    public function hydrateVolumesAndCron(InstallBlueprintDto $blueprint): void
    {
        $storageDir = rtrim($this->rootDir, '/\\') . '/storage';
        if (is_file($storageDir . '/topology.php')) {
            $this->assignContainerWwwDataOwnerIfRoot($storageDir . '/topology.php');
        }
        foreach ($blueprint->enabledTiers as $tier) {
            $this->syncTierContainerStorage($tier, $storageDir, $blueprint->dockerPanelWritableCode);
        }

        $this->runDockerOrFail(
            ['docker', 'exec', 'ammonly_ingress', 'nginx', '-s', 'reload'],
            'Nginx ingress reload failed'
        );
        $this->registerHostCronJobs($blueprint);
    }

    /** Runs a post-startup HTTP smoke probe against `ammonly_ingress` to confirm live readiness. */
    public function verifyIngressSmokeHealth(): void
    {
        $probe = 'wget -q --spider --no-check-certificate --header="Host: ingress" https://127.0.0.1/ || exit 1';
        $this->runDockerOrFail(
            ['docker', 'exec', 'ammonly_ingress', 'sh', '-c', $probe],
            'Post-install HTTPS smoke check on ammonly_ingress failed'
        );
    }

    private function syncTierContainerStorage(string $tier, string $storageDir, bool $panelWritableCode): void
    {
        $desc = $this->tierResolver->resolve($tier);
        if ($desc === null) {
            throw new InstallerException(sprintf("Unsupported tier '%s' for Docker volume synchronization.", $tier));
        }
        $safeTier = $desc->name;
        $container = 'ammonly_' . $safeTier;
        $this->repairTierVolumeOwnership($safeTier, $panelWritableCode);
        $scopedFiles = $this->configScoper->renderScopedConfigs($this->rootDir, $safeTier);

        $stagingDir = InstallerFileSystemHelper::createPrivateTempDir('ammonly_cfg_stage_' . $safeTier . '_');
        try {
            foreach ($scopedFiles as $fileName => $phpCode) {
                $stagedPath = $stagingDir . '/' . $fileName;
                InstallerFileSystemHelper::writeSecretFile($stagedPath, $phpCode, 0640);
                $this->assignContainerWwwDataOwnerIfRoot($stagedPath);
                $this->runDockerOrFail(
                    ['docker', 'cp', $stagedPath, "{$container}:/var/www/html/config/settings/{$fileName}"],
                    sprintf("Failed to copy scoped '%s' into container '%s'", $fileName, $container)
                );
            }
            $this->stageAndCopyClusterAssets($desc->isPanel, $storageDir, $stagingDir, $container);
        } finally {
            InstallerFileSystemHelper::removeDirectoryRecursive($stagingDir);
        }

        $sharedReset = ($safeTier === 'panel' && $panelWritableCode)
            ? '&& touch /var/www/html/runtime/.opcache_reset '
            : '';
        $fixAndReload = 'mkdir -p /var/www/html/storage/cluster /var/www/html/storage/runtime '
            . '/var/www/html/storage/cache /var/www/html/storage/logs '
            . '/var/www/html/storage/uploads /var/www/html/storage/temp /var/www/html/config/settings '
            . '&& touch /var/www/html/storage/runtime/.opcache_reset '
            . $sharedReset
            . '&& chmod 0750 /var/www/html/config/settings '
            . '&& (chmod 0640 /var/www/html/config/settings/*.php 2>/dev/null || true) '
            . '&& (kill -USR2 1 2>/dev/null || true)';
        $this->runDockerOrFail(
            ['docker', 'exec', '-u', 'www-data', $container, 'sh', '-c', $fixAndReload],
            sprintf("Failed to synchronize permissions and reload PHP-FPM in '%s'", $container)
        );
    }

    private function repairTierVolumeOwnership(string $safeTier, bool $panelWritableCode): void
    {
        $root = rtrim($this->rootDir, '/\\');
        $mounts = [
            '-v', "ammonly_vol_{$safeTier}_storage:/mnt/storage",
            '-v', "ammonly_vol_{$safeTier}_cluster:/mnt/cluster",
            '-v', "ammonly_vol_{$safeTier}_settings:/mnt/settings",
        ];
        $targets = ['/mnt/storage', '/mnt/cluster', '/mnt/settings'];
        if ($safeTier === 'panel' && $panelWritableCode) {
            foreach (self::PANEL_CODE_DIRS as $dir) {
                if (is_dir($root . '/' . $dir)) {
                    array_push($mounts, '-v', "{$root}/{$dir}:/mnt/{$dir}");
                    $targets[] = "/mnt/{$dir}";
                }
            }
        }
        $cmd = [
            'docker', 'run', '--rm', '--user', 'root', ...$mounts,
            '--entrypoint', 'chown', "ammonly/app:{$safeTier}", '-R', 'www-data:www-data', ...$targets,
        ];
        $this->runDockerOrFail($cmd, sprintf("Failed to normalize Docker volume ownership for tier '%s'", $safeTier));
    }

    private function stageAndCopyClusterAssets(
        bool $isPanel, string $storageDir, string $stagingDir, string $container,
    ): void {
        $clusterFiles = ['cluster_ca.crt' => 0640, 'node_cert_fingerprint.txt' => 0640];
        if ($isPanel) {
            $clusterFiles += [
                'paired_peers.json' => 0600, 'node_identity.key' => 0600, 'node_identity.pub.json' => 0640,
            ];
        }
        foreach ($clusterFiles as $fileName => $mode) {
            $localFile = $storageDir . '/cluster/' . $fileName;
            if (!is_file($localFile)) {
                continue;
            }
            $stagedCluster = $stagingDir . '/' . $fileName;
            InstallerFileSystemHelper::safeCopy($localFile, $stagedCluster);
            InstallerFileSystemHelper::invokeQuietly(static fn(): bool => chmod($stagedCluster, $mode));
            $this->assignContainerWwwDataOwnerIfRoot($stagedCluster);
            $this->runDockerOrFail(
                ['docker', 'cp', $stagedCluster, "{$container}:/var/www/html/storage/cluster/{$fileName}"],
                sprintf("Failed to copy cluster asset '%s' into container '%s'", $fileName, $container)
            );
        }
    }

    private function assignContainerWwwDataOwnerIfRoot(string $path): void
    {
        if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() === 0) {
            InstallerFileSystemHelper::invokeQuietly(static fn(): bool => chown($path, 82) && chgrp($path, 82));
        }
    }

    /** @param list<string> $command */
    private function runDockerOrFail(array $command, string $contextLabel): void
    {
        $res = $this->commandRunner->run($command, [], $this->rootDir);
        if ($res['exitCode'] !== 0) {
            $detail = trim($res['stderr'] ?: $res['stdout']);
            throw new InstallerException(
                $detail !== '' ? "{$contextLabel}: {$detail}" : "{$contextLabel} (exit {$res['exitCode']})."
            );
        }
    }

    private function registerHostCronJobs(InstallBlueprintDto $blueprint): void
    {
        if (preg_match('/[\r\n\0]/', $this->rootDir) === 1) {
            throw new InstallerException('Root directory path contains illegal newline or null characters.');
        }
        $cronLines = [];
        foreach ($blueprint->enabledTiers as $tier) {
            $desc = $this->tierResolver->resolve($tier);
            if ($desc === null) {
                throw new InstallerException(sprintf("Unsupported tier '%s' in host CRON registration.", $tier));
            }
            $safeTier = $desc->name;
            $cronLines[] = "* * * * * docker exec ammonly_{$safeTier} php bin/cron --tier={$safeTier} >/dev/null 2>&1";
        }
        if ($blueprint->tlsMode === InstallBlueprintDto::TLS_LETSENCRYPT) {
            $mountArg = escapeshellarg(rtrim($this->rootDir, '/\\') . '/storage/certbot:/var/www/certbot');
            $certbotImage = $blueprint->resolveDockerImage('certbot', DockerComposeStackReconciler::CERTBOT_IMAGE);
            $cronLines[] = '15 3 * * * docker run --rm -v /etc/letsencrypt:/etc/letsencrypt '
                . '-v ' . $mountArg . ' ' . $certbotImage . ' renew --quiet '
                . '&& docker exec ammonly_ingress nginx -s reload >/dev/null 2>&1';
        }
        $readRes = $this->commandRunner->run(['crontab', '-l'], [], $this->rootDir);
        $merged = $readRes['exitCode'] === 0 ? $this->splitNonEmptyLines($readRes['stdout']) : [];
        foreach ($cronLines as $entry) {
            if (!in_array($entry, $merged, true)) {
                $merged[] = $entry;
            }
        }
        $writeRes = $this->commandRunner->run(['crontab', '-'], [], $this->rootDir, implode("\n", $merged) . "\n");
        if ($writeRes['exitCode'] !== 0) {
            throw new InstallerException(
                'Failed to install host CRON jobs: ' . trim($writeRes['stderr'] ?: $writeRes['stdout'])
            );
        }
    }

    /** @return list<string> */
    private function splitNonEmptyLines(string $raw): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            $clean = rtrim($line, "\r\n");
            if (trim($clean) !== '') {
                $out[] = $clean;
            }
        }
        return $out;
    }

    private function canResolveDbHostDirectly(string $dbHost): bool
    {
        if ($this->networkProbe !== null) {
            return (bool) ($this->networkProbe)($dbHost);
        }
        return filter_var($dbHost, FILTER_VALIDATE_IP) !== false
            || $dbHost === 'localhost'
            || gethostbyname($dbHost) !== $dbHost;
    }

    private function pauseSeconds(int $seconds): void
    {
        $this->sleepCallback !== null ? ($this->sleepCallback)($seconds) : sleep($seconds);
    }
}
