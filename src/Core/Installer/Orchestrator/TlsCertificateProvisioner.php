<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Orchestrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Contract\ShellCommandRunnerInterface;
use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\Infrastructure\NativeShellCommandRunner;
use App\Core\Installer\InstallerException;
use App\Core\Installer\Service\InstallerFileSystemHelper;
use Closure;
use InvalidArgumentException;
use OpenSSLCertificate;

/**
 * Provisions TLS certificates according to the operator's explicit choice:
 *  - letsencrypt: Host or containerized Certbot ACME HTTP-01 (`--standalone` or `--webroot`)
 *  - cluster-ca: Local Ammonly Cluster Root CA + X.509 SAN leaf certificate + SHA-256 pinning
 *  - custom-pem: Validated operator-supplied X.509 PEM certificate and matching private key
 */
final readonly class TlsCertificateProvisioner
{
    private const string CLUSTER_STORAGE_SUBDIR = '/storage/cluster';
    private const string TLS_STORAGE_SUBDIR = '/storage/tls';
    private const string NODE_CERT_FINGERPRINT_FILE = '/node_cert_fingerprint.txt';

    private ShellCommandRunnerInterface $commandRunner;
    private ClusterCaCertificateAuthority $caEngine;
    private ?Closure $port80BoundProbe;

    /**
     * @param (callable(): bool)|null $port80BoundProbe Optional override checking whether local port 80 is bound.
     */
    public function __construct(
        private string $rootDir,
        ?ShellCommandRunnerInterface $commandRunner = null,
        ?callable $port80BoundProbe = null,
        ?ClusterCaCertificateAuthority $caEngine = null,
    ) {
        $this->commandRunner = $commandRunner ?? new NativeShellCommandRunner();
        $this->port80BoundProbe = $port80BoundProbe !== null ? Closure::fromCallable($port80BoundProbe) : null;
        $this->caEngine = $caEngine ?? new ClusterCaCertificateAuthority();
    }

    /**
     * @param list<string> $sanIps Optional IP addresses to include in cluster-ca SAN extension.
     * @return array{
     *     mode: string,
     *     cert_path: string,
     *     key_path: string,
     *     container_cert_path: string,
     *     container_key_path: string,
     *     ca_cert_path: string|null,
     *     cert_fingerprint: string|null
     * }
     */
    public function provision(InstallBlueprintDto $blueprint, array $sanIps = []): array
    {
        return match ($blueprint->tlsMode) {
            InstallBlueprintDto::TLS_LETSENCRYPT => $this->provisionLetsEncrypt($blueprint),
            InstallBlueprintDto::TLS_CLUSTER_CA => $this->provisionClusterCa($blueprint, $sanIps),
            InstallBlueprintDto::TLS_CUSTOM_PEM => $this->provisionCustomPem($blueprint),
            default => throw new InvalidArgumentException("Unsupported TLS mode '{$blueprint->tlsMode}'."),
        };
    }

    /**
     * Signs an isolated node leaf certificate using the local Cluster Root CA in memory
     * so `cluster_ca.key` never has to be copied over SSH/SCP to subordinate nodes.
     *
     * @return array{cert_pem: string, key_pem: string, ca_cert_pem: string, fingerprint: string}
     */
    public function issueNodeLeafFromClusterCa(string $domain, string $hostIp): array
    {
        $clusterDir = rtrim($this->rootDir, '/\\') . self::CLUSTER_STORAGE_SUBDIR;
        $tlsDir = rtrim($this->rootDir, '/\\') . self::TLS_STORAGE_SUBDIR;
        InstallerFileSystemHelper::ensureDirectory($clusterDir, 0750);
        InstallerFileSystemHelper::ensureDirectory($tlsDir, 0750);

        [$caCertPem, $caKeyPem] = $this->caEngine->loadOrCreateRootCa($clusterDir);
        [$leafCertPem, $leafKeyPem] = $this->caEngine->signLeafKeypair(
            $tlsDir,
            [$domain],
            $hostIp !== '' ? [$hostIp] : [],
            $caCertPem,
            $caKeyPem
        );

        return [
            'cert_pem' => $leafCertPem,
            'key_pem' => $leafKeyPem,
            'ca_cert_pem' => $caCertPem,
            'fingerprint' => $this->caEngine->computeCertFingerprint($leafCertPem),
        ];
    }

    public function computeCertFingerprint(OpenSSLCertificate|string $certificate): string
    {
        return $this->caEngine->computeCertFingerprint($certificate);
    }

    /**
     * @return array{
     *     mode: string,
     *     cert_path: string,
     *     key_path: string,
     *     container_cert_path: string,
     *     container_key_path: string,
     *     ca_cert_path: null,
     *     cert_fingerprint: string|null
     * }
     */
    private function provisionLetsEncrypt(InstallBlueprintDto $blueprint): array
    {
        $domains = array_values(array_unique(array_values($blueprint->tierDomains)));
        if ($domains === []) {
            $domains = [$blueprint->baseDomain];
        }
        $primaryDomain = $domains[0];
        $certbotDir = rtrim($this->rootDir, '/\\') . '/storage/certbot';
        InstallerFileSystemHelper::ensureDirectory($certbotDir, 0755);

        $useWebroot = $this->isPort80Bound();
        $hostArgs = $useWebroot ? ['--webroot', '-w', $certbotDir] : ['--standalone'];
        $baseArgs = [
            '--non-interactive', '--agree-tos',
            '--email', (string) $blueprint->tlsEmail,
            '--cert-name', 'ammonly',
        ];
        foreach ($domains as $domain) {
            $baseArgs[] = '-d';
            $baseArgs[] = $domain;
        }

        $result = $this->commandRunner->run(array_merge(['certbot', 'certonly'], $hostArgs, $baseArgs));
        if ($this->isCertbotMissing($result)) {
            $dockerCmd = [
                'docker', 'run', '--rm',
                '-v', '/etc/letsencrypt:/etc/letsencrypt',
                '-v', $certbotDir . ':/var/www/certbot',
            ];
            if (!$useWebroot) {
                array_push($dockerCmd, '-p', '80:80');
            }
            $modeArgs = $useWebroot ? ['--webroot', '-w', '/var/www/certbot'] : ['--standalone'];
            $certbotImg = $blueprint->resolveDockerImage(
                'certbot',
                \App\Core\Updater\Service\DockerComposeStackReconciler::CERTBOT_IMAGE
            );
            $result = $this->commandRunner->run(
                array_merge($dockerCmd, [$certbotImg, 'certonly'], $modeArgs, $baseArgs)
            );
        }

        if ($result['exitCode'] !== 0) {
            throw new InstallerException(
                sprintf(
                    "Let's Encrypt provisioning failed for '%s' (exit %d): %s",
                    $primaryDomain,
                    $result['exitCode'],
                    trim($result['stderr'] ?: $result['stdout'])
                )
            );
        }

        $certPath = '/etc/letsencrypt/live/ammonly/fullchain.pem';
        $keyPath = '/etc/letsencrypt/live/ammonly/privkey.pem';
        $fingerprint = is_file($certPath)
            ? $this->caEngine->computeCertFingerprint(InstallerFileSystemHelper::safeReadFile($certPath))
            : null;

        return [
            'mode' => InstallBlueprintDto::TLS_LETSENCRYPT,
            'cert_path' => $certPath,
            'key_path' => $keyPath,
            'container_cert_path' => $certPath,
            'container_key_path' => $keyPath,
            'ca_cert_path' => null,
            'cert_fingerprint' => $fingerprint,
        ];
    }

    /**
     * @param list<string> $sanIps
     * @return array{
     *     mode: string,
     *     cert_path: string,
     *     key_path: string,
     *     container_cert_path: string,
     *     container_key_path: string,
     *     ca_cert_path: string,
     *     cert_fingerprint: string
     * }
     */
    private function provisionClusterCa(InstallBlueprintDto $blueprint, array $sanIps): array
    {
        $clusterDir = rtrim($this->rootDir, '/\\') . self::CLUSTER_STORAGE_SUBDIR;
        $tlsDir = rtrim($this->rootDir, '/\\') . self::TLS_STORAGE_SUBDIR;
        InstallerFileSystemHelper::ensureDirectory($clusterDir, 0750);
        InstallerFileSystemHelper::ensureDirectory($tlsDir, 0750);

        [$caCertPem, $caKeyPem, $caCertPath] = $this->caEngine->loadOrCreateRootCa($clusterDir);
        $rawDomains = array_merge([$blueprint->baseDomain], array_values($blueprint->tierDomains));
        $domains = array_values(array_unique($rawDomains));
        [$leafCertPem, $leafKeyPem] = $this->caEngine->signLeafKeypair(
            $tlsDir,
            $domains,
            $sanIps,
            $caCertPem,
            $caKeyPem
        );

        $certPath = $tlsDir . '/fullchain.pem';
        $keyPath = $tlsDir . '/privkey.pem';
        InstallerFileSystemHelper::writeFile($certPath, $leafCertPem . $caCertPem, 0640);
        InstallerFileSystemHelper::writeSecretFile($keyPath, $leafKeyPem, 0600);

        $fingerprint = $this->caEngine->computeCertFingerprint($leafCertPem);
        InstallerFileSystemHelper::writeFile($clusterDir . self::NODE_CERT_FINGERPRINT_FILE, $fingerprint . "\n", 0640);

        return [
            'mode' => InstallBlueprintDto::TLS_CLUSTER_CA,
            'cert_path' => $certPath,
            'key_path' => $keyPath,
            'container_cert_path' => '/etc/ammonly/tls/fullchain.pem',
            'container_key_path' => '/etc/ammonly/tls/privkey.pem',
            'ca_cert_path' => $caCertPath,
            'cert_fingerprint' => $fingerprint,
        ];
    }

    /**
     * @return array{
     *     mode: string,
     *     cert_path: string,
     *     key_path: string,
     *     container_cert_path: string,
     *     container_key_path: string,
     *     ca_cert_path: null,
     *     cert_fingerprint: string
     * }
     */
    private function provisionCustomPem(InstallBlueprintDto $blueprint): array
    {
        $srcCert = InstallerFileSystemHelper::resolvePathAgainstRoot(
            (string) $blueprint->customCertPath, $this->rootDir
        );
        $srcKey = InstallerFileSystemHelper::resolvePathAgainstRoot(
            (string) $blueprint->customKeyPath, $this->rootDir
        );
        if (!is_file($srcCert) || !is_readable($srcCert)) {
            throw new InvalidArgumentException(sprintf("Custom TLS certificate not readable: '%s'.", $srcCert));
        }
        if (!is_file($srcKey) || !is_readable($srcKey)) {
            throw new InvalidArgumentException(sprintf("Custom TLS private key not readable: '%s'.", $srcKey));
        }

        $certPem = InstallerFileSystemHelper::safeReadFile($srcCert);
        $keyPem = InstallerFileSystemHelper::safeReadFile($srcKey);
        $certObj = InstallerFileSystemHelper::invokeQuietly(static fn(): mixed => openssl_x509_read($certPem));
        if (!$certObj instanceof OpenSSLCertificate) {
            throw new InvalidArgumentException('Provided custom TLS certificate is not a valid X.509 PEM file.');
        }
        $keyObj = InstallerFileSystemHelper::invokeQuietly(static fn(): mixed => openssl_pkey_get_private($keyPem));
        if ($keyObj === false) {
            throw new InvalidArgumentException('Provided custom TLS private key is not a valid PEM key.');
        }
        if (!openssl_x509_check_private_key($certObj, $keyObj)) {
            throw new InvalidArgumentException('Provided custom TLS certificate and private key do not match.');
        }

        $tlsDir = rtrim($this->rootDir, '/\\') . self::TLS_STORAGE_SUBDIR;
        $clusterDir = rtrim($this->rootDir, '/\\') . self::CLUSTER_STORAGE_SUBDIR;
        InstallerFileSystemHelper::ensureDirectory($tlsDir, 0750);
        InstallerFileSystemHelper::ensureDirectory($clusterDir, 0750);

        $certPath = $tlsDir . '/fullchain.pem';
        $keyPath = $tlsDir . '/privkey.pem';
        InstallerFileSystemHelper::writeFile($certPath, $certPem, 0640);
        InstallerFileSystemHelper::writeSecretFile($keyPath, $keyPem, 0600);

        $fingerprint = $this->caEngine->computeCertFingerprint($certObj);
        InstallerFileSystemHelper::writeFile($clusterDir . self::NODE_CERT_FINGERPRINT_FILE, $fingerprint . "\n", 0640);

        return [
            'mode' => InstallBlueprintDto::TLS_CUSTOM_PEM,
            'cert_path' => $certPath,
            'key_path' => $keyPath,
            'container_cert_path' => '/etc/ammonly/tls/fullchain.pem',
            'container_key_path' => '/etc/ammonly/tls/privkey.pem',
            'ca_cert_path' => null,
            'cert_fingerprint' => $fingerprint,
        ];
    }

    /** @param array{exitCode: int, stdout: string, stderr: string} $result */
    private function isCertbotMissing(array $result): bool
    {
        return $result['exitCode'] === 127
            || str_contains(strtolower($result['stderr']), 'not found')
            || str_contains(strtolower($result['stderr']), 'not recognized');
    }

    private function isPort80Bound(): bool
    {
        if ($this->port80BoundProbe !== null) {
            return (bool) ($this->port80BoundProbe)();
        }
        $sock = InstallerFileSystemHelper::invokeQuietly(static function (): mixed {
            $errno = 0;
            $errstr = '';

            return fsockopen('127.0.0.1', 80, $errno, $errstr, 0.15);
        });
        if (is_resource($sock)) {
            fclose($sock);
            return true;
        }

        return false;
    }
}
