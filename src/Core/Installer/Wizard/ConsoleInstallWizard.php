<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Wizard;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\Dto\InstallNodeSpecDto;
use App\Core\Installer\InstallerException;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;

/**
 * Interactive Console TUI Wizard guiding operators through topology, selective tier,
 * subdomain/IP, shared or per-node SSH credentials, hidden password prompts, and explicit TLS strategy.
 */
final readonly class ConsoleInstallWizard
{
    private ConsoleWizardPrompter $io;

    /**
     * @param resource|null                $inputStream
     * @param resource|null                $outputStream
     * @param (callable(bool): mixed)|null $echoToggleCallback Optional TTY echo controller.
     */
    public function __construct($inputStream = null, $outputStream = null, ?callable $echoToggleCallback = null)
    {
        $this->io = new ConsoleWizardPrompter($inputStream, $outputStream, $echoToggleCallback);
    }

    /**
     * @return array{blueprint: InstallBlueprintDto, secrets: array<string, string>, exportPath: string|null}
     */
    public function runInteractive(): array
    {
        $this->io->writeln('');
        $this->io->writeln('==============================================================================');
        $this->io->writeln('        Ammonly Enterprise Console Installer — Interactive Wizard');
        $this->io->writeln('==============================================================================');

        $topologyMode = $this->promptTopologyMode();
        $runtimeMode = $this->promptRuntimeMode();
        $enabledTiers = $this->promptEnabledTiers($topologyMode);
        [$routingMode, $baseDomain, $tierDomains] = $this->promptRoutingAndDomains($topologyMode, $enabledTiers);

        $secrets = [];
        $nodes = [];
        if ($topologyMode === InstallBlueprintDto::TOPOLOGY_DISTRIBUTED_SSH) {
            [$nodes, $sshSecrets] = $this->promptDistributedNodes($enabledTiers, $tierDomains);
            $secrets = array_merge($secrets, $sshSecrets);
        }

        [$tlsMode, $tlsEmail, $certPath, $keyPath, $configureFirewall] = $this->promptSecurityAndTls($runtimeMode);
        [$dbHost, $dbPort, $dbName, $dbUser, $dbPass] = $this->promptDatabase($runtimeMode);
        if ($dbPass !== '') {
            $secrets['AMMONLY_DB_ADMIN_PASS'] = $dbPass;
        }

        [$adminEmail, $adminPass] = $this->promptAdminCredentials();
        $secrets['AMMONLY_ADMIN_PASS'] = $adminPass;

        $blueprint = new InstallBlueprintDto(
            topologyMode: $topologyMode,
            runtimeMode: $runtimeMode,
            enabledTiers: $enabledTiers,
            routingMode: $routingMode,
            baseDomain: $baseDomain,
            tierDomains: $tierDomains,
            tlsMode: $tlsMode,
            tlsEmail: $tlsEmail,
            customCertPath: $certPath,
            customKeyPath: $keyPath,
            configureFirewall: $configureFirewall,
            nodes: $nodes,
            adminEmail: $adminEmail,
            adminPasswordEnv: 'AMMONLY_ADMIN_PASS',
            dbHost: $dbHost,
            dbPort: $dbPort,
            dbName: $dbName,
            dbAdminUser: $dbUser,
            dbAdminPassEnv: 'AMMONLY_DB_ADMIN_PASS'
        );

        return [
            'blueprint' => $blueprint,
            'secrets' => $secrets,
            'exportPath' => $this->promptConfirmationAndExport($blueprint),
        ];
    }

    private function promptTopologyMode(): string
    {
        $this->io->writeln("\n[Step 1/6] Select Deployment Topology:");
        $this->io->writeln('  [1] Single Server — Selected tiers on this server (shared isolated DB)');
        $this->io->writeln('  [2] Distributed Multi-Server (SSH) — Each tier on its own server & physical DB');
        $this->io->writeln('  [3] Standalone Single-Tier Node — Install 1 tier here + generate Panel Join Token');

        return match ($this->io->ask('Enter choice [1-3]', '1')) {
            '2' => InstallBlueprintDto::TOPOLOGY_DISTRIBUTED_SSH,
            '3' => InstallBlueprintDto::TOPOLOGY_STANDALONE_NODE,
            default => InstallBlueprintDto::TOPOLOGY_SINGLE_SERVER,
        };
    }

    private function promptRuntimeMode(): string
    {
        $this->io->writeln("\nSelect Execution Runtime:");
        $this->io->writeln('  [1] Docker Production Stack (Nginx TLS + PHP 8.6-FPM + MariaDB 12.3 + Gotenberg)');
        $this->io->writeln('  [2] Native Host PHP & MariaDB / MySQL (Existing host database)');

        return $this->io->ask('Enter choice [1-2]', '1') === '2'
            ? InstallBlueprintDto::RUNTIME_NATIVE
            : InstallBlueprintDto::RUNTIME_DOCKER;
    }

    /** @return list<string> */
    private function promptEnabledTiers(string $topologyMode): array
    {
        $cpSlug = TierRegistry::controlPlaneDescriptor()->name ?? 'panel';
        $allTiers = TierRegistry::names();
        $tierList = implode(', ', $allTiers);
        $defaultWorkload = array_find($allTiers, static fn(string $t): bool => $t !== $cpSlug) ?? 'workspace';
        $this->io->writeln("\n[Step 2/6] Select Tiers to Install:");
        if ($topologyMode === InstallBlueprintDto::TOPOLOGY_STANDALONE_NODE) {
            $this->io->writeln('  Available standalone tiers: ' . $tierList);

            return [strtolower($this->io->ask('Tier name to install on this server', $defaultWorkload))];
        }

        $this->io->writeln('  [1] Complete Ecosystem: ' . $tierList);
        $this->io->writeln("  [2] Core Business Suite: {$cpSlug}, workspace (without cms)");
        $this->io->writeln("  [3] Public Web Suite: {$cpSlug}, cms");
        $this->io->writeln("  [4] Custom subset (comma-separated, {$cpSlug} is always included)");

        return match ($this->io->ask('Enter choice [1-4]', '1')) {
            '2' => [$cpSlug, 'workspace'],
            '3' => [$cpSlug, 'cms'],
            '4' => $this->promptCustomTierSubset($cpSlug),
            default => $allTiers,
        };
    }

    /** @return list<string> */
    private function promptCustomTierSubset(string $cpSlug = 'panel'): array
    {
        $example = implode(',', TierRegistry::names());
        $raw = $this->io->ask("Enter comma-separated tiers (e.g. {$example})", "{$cpSlug},workspace");
        $parts = array_filter(array_map('trim', explode(',', strtolower($raw))));
        if (!in_array($cpSlug, $parts, true)) {
            array_unshift($parts, $cpSlug);
        }

        return array_values($parts);
    }

    /**
     * @param list<string> $enabledTiers
     * @return array{0: string, 1: string, 2: array<string, string>}
     */
    private function promptRoutingAndDomains(string $topologyMode, array $enabledTiers): array
    {
        $this->io->writeln("\n[Step 3/6] Domain & Subdomain Assignment:");
        $baseDomain = strtolower($this->io->ask('Primary base domain (e.g. company.local or localhost)', 'localhost'));

        $routingMode = InstallBlueprintDto::ROUTING_SUBDOMAINS;
        if ($topologyMode === InstallBlueprintDto::TOPOLOGY_SINGLE_SERVER) {
            $this->io->writeln("  [1] Single-domain folder routing (https://{$baseDomain}/panel — dev/lab)");
            $this->io->writeln("  [2] Dedicated subdomains per tier (https://panel.{$baseDomain} — recommended)");
            $routingMode = $this->io->ask('Enter choice [1-2]', '2') === '2'
                ? InstallBlueprintDto::ROUTING_SUBDOMAINS
                : InstallBlueprintDto::ROUTING_PATHS;
        }

        $tierDomains = [];
        foreach ($enabledTiers as $tier) {
            $tierDomains[$tier] = $routingMode === InstallBlueprintDto::ROUTING_SUBDOMAINS
                ? strtolower($this->io->ask("Domain for tier '{$tier}'", "{$tier}.{$baseDomain}"))
                : $baseDomain;
        }

        return [$routingMode, $baseDomain, $tierDomains];
    }

    /**
     * @param list<string>          $enabledTiers
     * @param array<string, string> $tierDomains
     * @return array{0: list<InstallNodeSpecDto>, 1: array<string, string>}
     */
    private function promptDistributedNodes(array $enabledTiers, array $tierDomains): array
    {
        $this->io->writeln("\n[Step 4/6] Remote Server IP Mapping & SSH Credentials:");
        $sharedAns = strtolower($this->io->ask('Use shared SSH credentials for all remote servers? [Y/n]', 'y'));
        if (!str_starts_with($sharedAns, 'n')) {
            return $this->promptSharedSshNodes($enabledTiers, $tierDomains);
        }

        $nodes = [];
        $secrets = [];
        foreach ($enabledTiers as $tier) {
            $this->io->writeln("  -- Server configuration for tier '{$tier}' --");
            $ip = $this->io->askRequired("Server IP / Hostname for '{$tier}'");
            $user = $this->io->ask("SSH username for '{$tier}'", 'root');
            $port = (int) $this->io->ask("SSH port for '{$tier}'", '22');
            $keyPath = $this->io->ask("SSH private key path for '{$tier}' (empty for password)", '');
            $envName = 'AMMONLY_SSH_PASS_' . strtoupper($tier);
            if ($keyPath === '') {
                $secrets[$envName] = $this->io->askSecretRequired("SSH password for '{$tier}'");
            }
            $sudoAns = strtolower($this->io->ask("Use sudo on '{$tier}'? [y/N]", $user === 'root' ? 'n' : 'y'));
            $hostKeyFp = trim($this->io->ask(
                "Expected SSH host key SHA256 fingerprint for '{$tier}' (SHA256:..., or Enter for known_hosts)",
                ''
            ));
            $nodes[] = new InstallNodeSpecDto(
                tier: $tier,
                hostIp: $ip,
                domain: $tierDomains[$tier] ?? $tier,
                sshUser: $user,
                sshPort: $port,
                sshKeyPath: $keyPath !== '' ? $keyPath : null,
                sshOptions: [
                    'password_env' => $keyPath === '' ? $envName : null,
                    'sudo' => str_starts_with($sudoAns, 'y'),
                    'host_key_fingerprint' => $hostKeyFp !== '' ? $hostKeyFp : null,
                ]
            );
        }

        return [$nodes, $secrets];
    }

    /**
     * @param list<string>          $enabledTiers
     * @param array<string, string> $tierDomains
     * @return array{0: list<InstallNodeSpecDto>, 1: array<string, string>}
     */
    private function promptSharedSshNodes(array $enabledTiers, array $tierDomains): array
    {
        $sshUser = $this->io->ask('Shared SSH username', 'root');
        $sshPort = (int) $this->io->ask('Shared SSH port', '22');
        $sshKeyPath = $this->io->ask('SSH private key path (leave empty to use SSH password)', '');
        $secrets = [];
        if ($sshKeyPath === '') {
            $secrets['AMMONLY_SSH_PASS'] = $this->io->askSecretRequired(
                'SSH password (stored only in memory / .secrets.env)'
            );
        }
        $sudoAns = strtolower($this->io->ask('Use sudo on remote nodes? [y/N]', $sshUser === 'root' ? 'n' : 'y'));
        $useSudo = str_starts_with($sudoAns, 'y');

        $nodes = [];
        foreach ($enabledTiers as $tier) {
            $ip = $this->io->askRequired("Server IP / Hostname for tier '{$tier}'");
            $hostKeyFp = trim($this->io->ask(
                "Expected SSH host key SHA256 fingerprint for '{$tier}' (SHA256:..., or Enter for known_hosts)",
                ''
            ));
            $nodes[] = new InstallNodeSpecDto(
                tier: $tier,
                hostIp: $ip,
                domain: $tierDomains[$tier] ?? $tier,
                sshUser: $sshUser,
                sshPort: $sshPort,
                sshKeyPath: $sshKeyPath !== '' ? $sshKeyPath : null,
                sshOptions: [
                    'password_env' => $sshKeyPath === '' ? 'AMMONLY_SSH_PASS' : null,
                    'sudo' => $useSudo,
                    'host_key_fingerprint' => $hostKeyFp !== '' ? $hostKeyFp : null,
                ]
            );
        }

        return [$nodes, $secrets];
    }

    /** @return array{0: string, 1: ?string, 2: ?string, 3: ?string, 4: bool} */
    private function promptSecurityAndTls(string $runtimeMode): array
    {
        $this->io->writeln("\n[Step 5/6] Explicit TLS Certificate & Firewall Strategy (Operator Decision):");
        $this->io->writeln("  [1] Automatic Let's Encrypt (Certbot HTTP-01 for public DNS domains)");
        $this->io->writeln('  [2] Ammonly Cluster Root CA + X.509 SAN Certificates (private IPs/VLANs + SHA-256)');
        $this->io->writeln('  [3] Custom X.509 PEM Certificate & Private Key files');

        $tlsMode = match ($this->io->ask('Choose TLS mode [1-3]', '2')) {
            '1' => InstallBlueprintDto::TLS_LETSENCRYPT,
            '3' => InstallBlueprintDto::TLS_CUSTOM_PEM,
            default => InstallBlueprintDto::TLS_CLUSTER_CA,
        };

        $tlsEmail = $tlsMode === InstallBlueprintDto::TLS_LETSENCRYPT
            ? $this->io->askRequired("Contact e-mail for Let's Encrypt notifications")
            : null;
        $certPath = $tlsMode === InstallBlueprintDto::TLS_CUSTOM_PEM
            ? $this->io->askRequired('Path to fullchain PEM certificate')
            : null;
        $keyPath = $tlsMode === InstallBlueprintDto::TLS_CUSTOM_PEM
            ? $this->io->askRequired('Path to PEM private key')
            : null;

        $configureFirewall = $runtimeMode === InstallBlueprintDto::RUNTIME_DOCKER
            && str_starts_with(
                strtolower($this->io->ask('Configure host UFW firewall (allow 22, 80, 443 only)? [y/N]', 'n')),
                'y'
            );

        return [$tlsMode, $tlsEmail, $certPath, $keyPath, $configureFirewall];
    }

    /** @return array{0: string, 1: int, 2: string, 3: string, 4: string} */
    private function promptDatabase(string $runtimeMode): array
    {
        if ($runtimeMode === InstallBlueprintDto::RUNTIME_DOCKER) {
            return ['db_mysql', 3306, 'ammonly_dev', 'root', ''];
        }

        $this->io->writeln("\nNative MySQL / MariaDB Connection:");
        return [
            $this->io->ask('Database Host', '127.0.0.1'),
            (int) $this->io->ask('Database Port', '3306'),
            $this->io->ask('Database Name', 'ammonly_dev'),
            $this->io->ask('Database Admin Username', 'root'),
            $this->io->askSecret('Database Admin Password (empty if none)'),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function promptAdminCredentials(): array
    {
        $this->io->writeln("\n[Step 6/6] Initial Superuser Administrator Credentials:");
        $email = '';
        while (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $email = $this->io->askRequired('Administrator E-mail');
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = $this->io->askSecret(
                'Administrator Password (min. 8 chars, upper+lower+digit, or Enter to auto-generate)'
            );
            if ($candidate === '') {
                $generated = $this->io->generateStrongPassword();
                $this->io->writeln("  Generated Administrator Password: {$generated}");
                return [$email, $generated];
            }
            if (!$this->io->meetsPasswordPolicy($candidate)) {
                $this->io->writeln('  Password must be >= 8 chars and include uppercase, lowercase, and a digit.');
                continue;
            }
            if ($this->io->askSecret('Confirm Administrator Password') === $candidate) {
                return [$email, $candidate];
            }
            $this->io->writeln('  Passwords do not match. Please try again.');
        }

        throw new InstallerException('Failed to confirm valid administrator password within 5 attempts.');
    }

    private function promptConfirmationAndExport(InstallBlueprintDto $blueprint): ?string
    {
        $this->io->writeln("\n------------------------------------------------------------------------------");
        $this->io->writeln(' Installation Blueprint Summary:');
        $this->io->writeln('   Topology Mode:   ' . $blueprint->topologyMode . ' (' . $blueprint->runtimeMode . ')');
        $this->io->writeln('   Selected Tiers:  ' . implode(', ', $blueprint->enabledTiers));
        $this->io->writeln('   Routing Mode:    ' . $blueprint->routingMode . ' (' . $blueprint->baseDomain . ')');
        $this->io->writeln('   TLS Strategy:    ' . $blueprint->tlsMode);
        $this->io->writeln('   Admin Account:   ' . $blueprint->adminEmail);
        $this->io->writeln('------------------------------------------------------------------------------');

        $exportAns = $this->io->ask('Optional path to export reusable JSON config (Enter to skip)', '');
        $confirm = strtolower($this->io->ask('Proceed with installation now? [Y/n]', 'y'));
        if ($confirm === 'n' || $confirm === 'no') {
            throw new InvalidArgumentException('Installation cancelled by operator.');
        }

        return $exportAns !== '' ? $exportAns : null;
    }
}
