<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Contract\ShellCommandRunnerInterface;
use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\Dto\InstallNodeSpecDto;
use App\Core\Installer\Infrastructure\NativeShellCommandRunner;
use App\Core\Installer\Orchestrator\RemoteSshNodeProvisioner;
use Closure;
use OpenSSLCertificate;
use RuntimeException;

/**
 * Performs non-destructive dry-run preflight checks against an installation blueprint
 * (`--config=... --dry-run`): disk capacity, local ports 80/443, TLS PEM/DNS prerequisites,
 * and SSH + sudo reachability across all distributed cluster nodes.
 */
final readonly class BlueprintPreflightValidator
{
    private const int MIN_DISK_BYTES = 536_870_912; // 512 MiB
    private const string BANNER_RULE = '==============================================================================';

    private ShellCommandRunnerInterface $commandRunner;
    private RemoteSshNodeProvisioner $sshProvisioner;
    private ?Closure $dnsResolver;
    private ?Closure $portInUseProbe;
    private ?Closure $freeDiskBytesProbe;

    /**
     * @param (callable(string): bool)|null $dnsResolver
     * @param (callable(int): bool)|null    $portInUseProbe
     * @param (callable(string): int)|null  $freeDiskBytesProbe
     */
    public function __construct(
        private string $rootDir,
        ?RemoteSshNodeProvisioner $sshProvisioner = null,
        ?ShellCommandRunnerInterface $commandRunner = null,
        ?callable $dnsResolver = null,
        ?callable $portInUseProbe = null,
        ?callable $freeDiskBytesProbe = null,
    ) {
        $this->commandRunner = $commandRunner ?? new NativeShellCommandRunner();
        $this->sshProvisioner = $sshProvisioner ?? new RemoteSshNodeProvisioner($this->rootDir, $this->commandRunner);
        $this->dnsResolver = $dnsResolver !== null ? Closure::fromCallable($dnsResolver) : null;
        $this->portInUseProbe = $portInUseProbe !== null ? Closure::fromCallable($portInUseProbe) : null;
        $this->freeDiskBytesProbe = $freeDiskBytesProbe !== null ? Closure::fromCallable($freeDiskBytesProbe) : null;
    }

    /**
     * @param array<string, string> $secretsMap
     * @return array{passed: bool, checks: list<array{name: string, passed: bool, warning: bool, detail: string}>}
     */
    public function validate(InstallBlueprintDto $blueprint, array $secretsMap = []): array
    {
        $checks = [];
        $checks[] = $this->checkDiskSpace();
        $checks = array_merge($checks, $this->checkTlsPrerequisites($blueprint));

        if (
            $blueprint->topologyMode !== InstallBlueprintDto::TOPOLOGY_DISTRIBUTED_SSH
            && $blueprint->runtimeMode === InstallBlueprintDto::RUNTIME_DOCKER
        ) {
            $checks = array_merge($checks, $this->checkLocalIngressPorts($secretsMap));
        } elseif (
            $blueprint->topologyMode !== InstallBlueprintDto::TOPOLOGY_DISTRIBUTED_SSH
            && $blueprint->runtimeMode === InstallBlueprintDto::RUNTIME_NATIVE
        ) {
            $checks = array_merge($checks, $this->checkNativeHostRequirements());
        }

        if ($blueprint->topologyMode === InstallBlueprintDto::TOPOLOGY_DISTRIBUTED_SSH) {
            $checks = array_merge($checks, $this->checkDistributedSshNodes($blueprint, $secretsMap));
        }

        $allPassed = true;
        foreach ($checks as $item) {
            if (!$item['passed']) {
                $allPassed = false;
                break;
            }
        }

        return ['passed' => $allPassed, 'checks' => $checks];
    }

    /**
     * @param array{passed: bool, checks: list<array{name: string, passed: bool, warning: bool, detail: string}>} $res
     */
    public function formatReport(array $res, InstallBlueprintDto $blueprint): string
    {
        $lines = [
            '',
            self::BANNER_RULE,
            '  Ammonly Blueprint Dry-Run Preflight [' . $blueprint->topologyMode . ']',
            self::BANNER_RULE,
            '  Tiers: ' . implode(', ', $blueprint->enabledTiers)
                . ' | Runtime: ' . $blueprint->runtimeMode
                . ' | TLS: ' . $blueprint->tlsMode,
            '------------------------------------------------------------------------------',
        ];
        foreach ($res['checks'] as $check) {
            $badge = $this->resolveCheckBadge($check);
            $lines[] = sprintf('  %-6s %-34s %s', $badge, $check['name'], $check['detail']);
        }
        $lines[] = '------------------------------------------------------------------------------';
        $lines[] = '  RESULT: ' . ($res['passed'] ? 'PASSED (Ready to install)' : 'FAILED (Fix issues above)');
        $lines[] = self::BANNER_RULE;

        return implode("\n", $lines) . "\n";
    }

    /** @param array{passed: bool, warning: bool} $check */
    private function resolveCheckBadge(array $check): string
    {
        if (!$check['passed']) {
            return '[FAIL]';
        }

        return $check['warning'] ? '[WARN]' : '[PASS]';
    }

    /** @return array{name: string, passed: bool, warning: bool, detail: string} */
    private function checkDiskSpace(): array
    {
        $free = $this->probeFreeDiskBytes();
        $freeMb = (int) round($free / 1_048_576);
        $ok = $free >= self::MIN_DISK_BYTES;

        return [
            'name' => 'Local Disk Free Space',
            'passed' => $ok,
            'warning' => false,
            'detail' => $ok
                ? "{$freeMb} MiB available (>= 512 MiB)"
                : "Insufficient disk space ({$freeMb} MiB < 512 MiB)",
        ];
    }

    private function probeFreeDiskBytes(): int
    {
        if ($this->freeDiskBytesProbe !== null) {
            return (int) ($this->freeDiskBytesProbe)($this->rootDir);
        }

        return InstallerFileSystemHelper::safeDiskFreeSpace($this->rootDir);
    }

    /** @return list<array{name: string, passed: bool, warning: bool, detail: string}> */
    private function checkTlsPrerequisites(InstallBlueprintDto $blueprint): array
    {
        if ($blueprint->tlsMode === InstallBlueprintDto::TLS_CLUSTER_CA) {
            $hasOpenSsl = extension_loaded('openssl');
            return [[
                'name' => 'OpenSSL X.509 Engine',
                'passed' => $hasOpenSsl,
                'warning' => false,
                'detail' => $hasOpenSsl ? 'ext-openssl loaded' : 'PHP ext-openssl is missing',
            ]];
        }

        if ($blueprint->tlsMode === InstallBlueprintDto::TLS_CUSTOM_PEM) {
            return $this->checkCustomPemPrerequisites($blueprint);
        }

        $checks = [];
        $domains = array_values(array_unique(array_values($blueprint->tierDomains)));
        foreach ($domains as $domain) {
            $clean = preg_replace('/:\d+$/', '', trim($domain)) ?? '';
            $resolved = $this->resolvesDns($clean);
            $checks[] = [
                'name' => "DNS Lookup ({$clean})",
                'passed' => $resolved,
                'warning' => false,
                'detail' => $resolved ? 'Public A/AAAA record resolved' : 'Domain did not resolve to a public IP',
            ];
        }

        return $checks;
    }

    /** @return list<array{name: string, passed: bool, warning: bool, detail: string}> */
    private function checkCustomPemPrerequisites(InstallBlueprintDto $blueprint): array
    {
        $certPath = InstallerFileSystemHelper::resolvePathAgainstRoot(
            (string) $blueprint->customCertPath, $this->rootDir
        );
        $keyPath = InstallerFileSystemHelper::resolvePathAgainstRoot(
            (string) $blueprint->customKeyPath, $this->rootDir
        );
        $certObj = is_file($certPath) && is_readable($certPath)
            ? InstallerFileSystemHelper::invokeQuietly(
                static fn(): mixed => openssl_x509_read(InstallerFileSystemHelper::safeReadFile($certPath))
            )
            : false;
        $keyObj = is_file($keyPath) && is_readable($keyPath)
            ? InstallerFileSystemHelper::invokeQuietly(
                static fn(): mixed => openssl_pkey_get_private(InstallerFileSystemHelper::safeReadFile($keyPath))
            )
            : false;
        $certOk = $certObj instanceof OpenSSLCertificate;
        $keyOk = $keyObj !== false;
        $pairOk = $certOk && $keyOk && openssl_x509_check_private_key($certObj, $keyObj);

        $checks = [
            [
                'name' => 'Custom X.509 Certificate', 'passed' => $certOk, 'warning' => false,
                'detail' => $certOk ? "Valid PEM ({$certPath})" : "Invalid or unreadable PEM ({$certPath})",
            ],
            [
                'name' => 'Custom Private Key', 'passed' => $keyOk, 'warning' => false,
                'detail' => $keyOk ? "Valid key ({$keyPath})" : "Invalid or unreadable key ({$keyPath})",
            ],
        ];
        if ($certOk && $keyOk) {
            $checks[] = [
                'name' => 'Custom TLS Keypair Match', 'passed' => $pairOk, 'warning' => false,
                'detail' => $pairOk ? 'Certificate matches private key' : 'Certificate does not match private key',
            ];
        }

        return $checks;
    }

    /**
     * @param array<string, string> $secretsMap
     * @return list<array{name: string, passed: bool, warning: bool, detail: string}>
     */
    private function checkLocalIngressPorts(array $secretsMap = []): array
    {
        $ps = $this->commandRunner->run(['docker', 'ps', '--format', '{{.Names}}'], [], $this->rootDir);
        $ingressRunning = $ps['exitCode'] === 0 && str_contains($ps['stdout'], 'ammonly_ingress');
        $httpPort = $this->resolveConfiguredIngressPort('AMMONLY_INGRESS_HTTP_BIND', 80, $secretsMap);
        $httpsPort = $this->resolveConfiguredIngressPort('AMMONLY_INGRESS_HTTPS_BIND', 443, $secretsMap);
        $out = [];
        foreach ([$httpPort, $httpsPort] as $port) {
            if (!$this->isLocalPortBound($port)) {
                $out[] = [
                    'name' => "Local TCP Port :{$port}", 'passed' => true,
                    'warning' => false, 'detail' => 'Port is free',
                ];
                continue;
            }
            $out[] = [
                'name' => "Local TCP Port :{$port}", 'passed' => $ingressRunning, 'warning' => $ingressRunning,
                'detail' => $ingressRunning
                    ? 'Bound by existing ammonly_ingress container'
                    : "Port :{$port} is already occupied by another host service",
            ];
        }

        return $out;
    }

    /** @param array<string, string> $secretsMap */
    private function resolveConfiguredIngressPort(string $envKey, int $defaultPort, array $secretsMap): int
    {
        $raw = trim((string) (
            $secretsMap[$envKey] ?? $_ENV[$envKey] ?? $_SERVER[$envKey] ?? (getenv($envKey) ?: '')
        ));
        if ($raw !== '' && preg_match('/:(\d{1,5})\z|\A(\d{1,5})\z/', $raw, $m) === 1) {
            $parsed = (int) ($m[1] !== '' ? $m[1] : ($m[2] ?? '0'));
            if ($parsed >= 1 && $parsed <= 65535) {
                return $parsed;
            }
        }

        return $defaultPort;
    }

    /** @return list<array{name: string, passed: bool, warning: bool, detail: string}> */
    private function checkNativeHostRequirements(): array
    {
        $sysReport = (new SystemRequirementsChecker($this->rootDir))->check();
        $missingExts = [];
        foreach ($sysReport['extensions'] as $ext) {
            if (!($sysReport['checks']['ext_' . $ext]['status'] ?? false)) {
                $missingExts[] = $ext;
            }
        }
        $phpCheck = $sysReport['checks']['php_version'];

        return [
            [
                'name' => 'Native Host PHP Runtime', 'passed' => $phpCheck['status'], 'warning' => false,
                'detail' => $phpCheck['current'] . ' (required ' . $phpCheck['required'] . ')',
            ],
            [
                'name' => 'Required PHP Extensions', 'passed' => $missingExts === [], 'warning' => false,
                'detail' => $missingExts === []
                    ? count($sysReport['extensions']) . ' extensions loaded'
                    : 'Missing: ' . implode(', ', $missingExts),
            ],
        ];
    }

    /**
     * @param array<string, string> $secretsMap
     * @return list<array{name: string, passed: bool, warning: bool, detail: string}>
     */
    private function checkDistributedSshNodes(InstallBlueprintDto $blueprint, array $secretsMap): array
    {
        $checks = [];
        foreach ($blueprint->enabledTiers as $tier) {
            $node = $blueprint->nodesByTier[$tier] ?? null;
            if (!$node instanceof InstallNodeSpecDto) {
                $checks[] = [
                    'name' => "SSH Node [{$tier}]", 'passed' => false,
                    'warning' => false, 'detail' => 'Missing node specification',
                ];
                continue;
            }
            try {
                $this->sshProvisioner->verifySshConnectivity($node, $secretsMap);
                if ($node->useSudo && $node->sshUser !== 'root') {
                    $this->sshProvisioner->verifyRemoteSudo($node, $secretsMap);
                }
                $checks[] = [
                    'name' => "SSH Node [{$tier}] ({$node->hostIp})", 'passed' => true, 'warning' => false,
                    'detail' => "Authenticated as {$node->sshUser}:{$node->sshPort}",
                ];
            } catch (RuntimeException $e) {
                $checks[] = [
                    'name' => "SSH Node [{$tier}] ({$node->hostIp})", 'passed' => false,
                    'warning' => false, 'detail' => $e->getMessage(),
                ];
            }
        }

        return $checks;
    }

    private function resolvesDns(string $domain): bool
    {
        if ($domain === '' || $domain === 'localhost' || filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        if ($this->dnsResolver !== null) {
            return (bool) ($this->dnsResolver)($domain);
        }

        $records = InstallerFileSystemHelper::invokeQuietly(
            static fn(): array|false => dns_get_record($domain, DNS_A | DNS_AAAA)
        );

        return is_array($records) && array_any($records, static function (array $record): bool {
            $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            return $ip !== ''
                && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        });
    }

    private function isLocalPortBound(int $port): bool
    {
        if ($this->portInUseProbe !== null) {
            return (bool) ($this->portInUseProbe)($port);
        }
        $sock = InstallerFileSystemHelper::invokeQuietly(static function () use ($port): mixed {
            $errno = 0;
            $errstr = '';

            return fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        });
        if (is_resource($sock)) {
            fclose($sock);
            return true;
        }

        return false;
    }
}
