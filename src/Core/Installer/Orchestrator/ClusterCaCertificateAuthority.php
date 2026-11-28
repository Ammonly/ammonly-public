<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Orchestrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\InstallerException;
use App\Core\Installer\Service\InstallerFileSystemHelper;
use OpenSSLCertificate;

/**
 * Internal X.509 Certificate Authority engine generating the 4096-bit Ammonly Cluster Root CA,
 * signing RSA-2048 SAN leaf certificates in memory, and computing SHA-256 X.509 fingerprints.
 */
final readonly class ClusterCaCertificateAuthority
{
    private const string DNS_HOSTNAME_PATTERN =
        '/\A[a-z\d](?:[a-z\d-]{0,61}[a-z\d])?(?:\.[a-z\d](?:[a-z\d-]{0,61}[a-z\d])?)*\z/i';

    /**
     * Loads an existing Cluster Root CA from `$clusterDir` or generates a new 10-year 4096-bit Root CA.
     *
     * @return array{0: string, 1: string, 2: string} `[caCertPem, caKeyPem, caCertPath]`
     */
    public function loadOrCreateRootCa(string $clusterDir): array
    {
        $caCertPath = $clusterDir . '/cluster_ca.crt';
        $caKeyPath = $clusterDir . '/cluster_ca.key';
        if (is_file($caCertPath) && is_file($caKeyPath)) {
            return [
                InstallerFileSystemHelper::safeReadFile($caCertPath),
                InstallerFileSystemHelper::safeReadFile($caKeyPath),
                $caCertPath,
            ];
        }

        $cnfPath = $this->writeCaOpenSslConfig($clusterDir);
        try {
            $caKey = openssl_pkey_new([
                'private_key_bits' => 4096,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'config' => $cnfPath,
            ]);
            if ($caKey === false) {
                throw new InstallerException('Failed to generate Ammonly Cluster Root CA private key.');
            }
            $dn = ['commonName' => 'Ammonly Cluster Internal Root CA', 'organizationName' => 'Ammonly'];
            $csr = openssl_csr_new($dn, $caKey, ['digest_alg' => 'sha256', 'config' => $cnfPath]);
            $cert = $csr !== false
                ? openssl_csr_sign(
                    $csr,
                    null,
                    $caKey,
                    3650,
                    ['digest_alg' => 'sha256', 'config' => $cnfPath, 'x509_extensions' => 'v3_ca'],
                    1
                )
                : false;
            if (!$cert instanceof OpenSSLCertificate) {
                throw new InstallerException('Failed to self-sign Ammonly Cluster Root CA certificate.');
            }
            $caCertPem = '';
            $caKeyPem = '';
            $certExported = openssl_x509_export($cert, $caCertPem);
            $keyExported = openssl_pkey_export($caKey, $caKeyPem, null, ['config' => $cnfPath]);
            if (!$certExported || $caCertPem === '' || !$keyExported || $caKeyPem === '') {
                throw new InstallerException('Failed to export Ammonly Cluster Root CA PEM artifacts.');
            }
        } finally {
            InstallerFileSystemHelper::removeFileIfExists($cnfPath);
        }

        InstallerFileSystemHelper::writeFile($caCertPath, $caCertPem, 0640);
        InstallerFileSystemHelper::writeSecretFile($caKeyPath, $caKeyPem, 0400);

        return [$caCertPem, $caKeyPem, $caCertPath];
    }

    /**
     * Signs a leaf X.509 SAN certificate + RSA-2048 private key in memory using the Root CA.
     *
     * @param list<string> $domains
     * @param list<string> $sanIps
     * @return array{0: string, 1: string} `[leafCertPem, leafKeyPem]`
     */
    public function signLeafKeypair(
        string $workDir,
        array $domains,
        array $sanIps,
        string $caCertPem,
        string $caKeyPem,
    ): array {
        $opensslCnfPath = $this->writeSanOpenSslConfig($workDir, $domains, $sanIps);
        try {
            $leafKey = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'config' => $opensslCnfPath,
            ]);
            if ($leafKey === false) {
                throw new InstallerException('Failed to generate node TLS RSA private key.');
            }

            $primaryCn = $this->extractSafeCommonName($domains);
            $dn = ['commonName' => $primaryCn, 'organizationName' => 'Ammonly Cluster Node'];
            $csr = openssl_csr_new($dn, $leafKey, ['digest_alg' => 'sha256', 'config' => $opensslCnfPath]);
            $signedCert = $csr !== false
                ? openssl_csr_sign(
                    $csr,
                    $caCertPem,
                    $caKeyPem,
                    825,
                    ['digest_alg' => 'sha256', 'config' => $opensslCnfPath, 'x509_extensions' => 'v3_leaf'],
                    random_int(1000, PHP_INT_MAX)
                )
                : false;
            if (!$signedCert instanceof OpenSSLCertificate) {
                throw new InstallerException('Failed to sign node TLS certificate with Ammonly Cluster CA.');
            }

            $leafCertPem = '';
            $leafKeyPem = '';
            $certExported = openssl_x509_export($signedCert, $leafCertPem);
            $keyExported = openssl_pkey_export($leafKey, $leafKeyPem, null, ['config' => $opensslCnfPath]);
            if (!$certExported || $leafCertPem === '' || !$keyExported || $leafKeyPem === '') {
                throw new InstallerException('Failed to export signed node TLS PEM certificate or private key.');
            }

            return [$leafCertPem, $leafKeyPem];
        } finally {
            InstallerFileSystemHelper::removeFileIfExists($opensslCnfPath);
        }
    }

    /**
     * Formats an X.509 certificate's SHA-256 digest as `SHA256:AA:BB:...`.
     */
    public function computeCertFingerprint(OpenSSLCertificate|string $certificate): string
    {
        $rawHex = InstallerFileSystemHelper::invokeQuietly(
            static fn(): string|false => openssl_x509_fingerprint($certificate, 'sha256')
        );
        if (!is_string($rawHex) || $rawHex === '') {
            throw new InstallerException('Failed to compute SHA-256 X.509 certificate fingerprint.');
        }

        return 'SHA256:' . implode(':', str_split(strtoupper($rawHex), 2));
    }

    /** @param list<string> $domains */
    private function extractSafeCommonName(array $domains): string
    {
        $first = trim((string) ($domains[0] ?? ''));
        $clean = (string) preg_replace('/:\d+$/', '', $first);
        if ($clean === '') {
            return 'localhost';
        }
        if (filter_var($clean, FILTER_VALIDATE_IP) !== false || $this->isValidDnsHostname($clean)) {
            return $clean;
        }

        return 'localhost';
    }

    private function writeCaOpenSslConfig(string $dir): string
    {
        $path = $dir . '/openssl_ca_' . bin2hex(random_bytes(4)) . '.cnf';
        $content = "[req]\ndistinguished_name = dn\nprompt = no\n[dn]\nCN = Ammonly Cluster Root CA\n"
            . "[v3_ca]\nbasicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign,cRLSign\n"
            . "subjectKeyIdentifier = hash\n";
        InstallerFileSystemHelper::writeFile($path, $content, 0600);

        return $path;
    }

    /**
     * @param list<string> $domains
     * @param list<string> $ips
     */
    private function writeSanOpenSslConfig(string $dir, array $domains, array $ips): string
    {
        $sanEntries = [];
        $dnsIdx = 1;
        foreach ($domains as $domain) {
            if (preg_match('/[\r\n\0]/', $domain) === 1) {
                throw new InstallerException('TLS SAN domain contains illegal control or newline characters.');
            }
            $clean = preg_replace('/:\d+$/', '', trim($domain)) ?? '';
            if ($clean === '') {
                continue;
            }
            if (filter_var($clean, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $clean;
                continue;
            }
            if (!$this->isValidDnsHostname($clean)) {
                throw new InstallerException(sprintf("Invalid TLS SAN DNS hostname '%s'.", $clean));
            }
            $sanEntries[] = "DNS.{$dnsIdx} = {$clean}";
            $dnsIdx++;
        }
        $sanEntries[] = "DNS.{$dnsIdx} = localhost";

        $ipIdx = 1;
        foreach (array_values(array_unique(array_merge(['127.0.0.1'], $ips))) as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $sanEntries[] = "IP.{$ipIdx} = {$ip}";
                $ipIdx++;
            }
        }

        $path = $dir . '/openssl_leaf_' . bin2hex(random_bytes(4)) . '.cnf';
        $content = "[req]\ndistinguished_name = dn\nprompt = no\n[dn]\nCN = localhost\n"
            . "[v3_leaf]\nbasicConstraints = CA:FALSE\n"
            . "keyUsage = critical,digitalSignature,keyEncipherment\n"
            . "extendedKeyUsage = serverAuth,clientAuth\n"
            . "subjectAltName = @alt_names\n[alt_names]\n"
            . implode("\n", $sanEntries) . "\n";
        InstallerFileSystemHelper::writeFile($path, $content, 0600);

        return $path;
    }

    private function isValidDnsHostname(string $candidate): bool
    {
        return strlen($candidate) <= 253
            && !str_contains($candidate, '..')
            && preg_match(self::DNS_HOSTNAME_PATTERN, $candidate) === 1;
    }
}
