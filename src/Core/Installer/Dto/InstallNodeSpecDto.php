<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\DockerTierManifestResolver;
use InvalidArgumentException;

/**
 * Immutable server node assignment for single-server, distributed-ssh, or standalone-node deployment.
 */
final readonly class InstallNodeSpecDto
{
    private const string HOSTNAME_PATTERN =
        '/\A[a-z\d](?:[a-z\d-]{0,61}[a-z\d])?(?:\.[a-z\d](?:[a-z\d-]{0,61}[a-z\d])?)*\z/i';
    private const string ENV_VAR_NAME_REGEX = '/\A[A-Z_][A-Z0-9_]{1,63}\z/';
    private const string SSH_HOST_KEY_REGEX =
        '/\A(?:ssh-(?:ed25519|rsa)|ecdsa-sha2-nistp(?:256|384|521))\s+[A-Za-z0-9+\/]+=*(?:\s+[^\r\n\0]+)?\z/';
    private const string SSH_FINGERPRINT_REGEX = '/\ASHA256:[A-Za-z0-9+\/]{43}=?\z/';

    public string $tier;
    public string $hostIp;
    public string $domain;
    public string $sshUser;
    public int $sshPort;
    public ?string $sshKeyPath;
    public ?string $sshPasswordEnv;
    public bool $useSudo;
    public string $remoteInstallDir;
    public ?string $sshHostKey;
    public ?string $sshHostKeyFingerprint;
    public ?string $sshKnownHostsPath;

    /**
     * @param array{
     *     password_env?: ?string,
     *     sudo?: bool,
     *     install_dir?: string,
     *     host_key?: ?string,
     *     host_key_fingerprint?: ?string,
     *     known_hosts_path?: ?string
     * } $sshOptions
     */
    public function __construct(
        string $tier,
        string $hostIp,
        string $domain,
        string $sshUser = 'root',
        int $sshPort = 22,
        ?string $sshKeyPath = null,
        array $sshOptions = [],
    ) {
        $normalizedTier = strtolower(trim($tier));
        $resolvedTier = (new DockerTierManifestResolver())->resolve($normalizedTier);
        if ($resolvedTier === null) {
            throw new InvalidArgumentException(sprintf("Unsupported tier '%s' in node specification.", $tier));
        }
        $normalizedTier = $resolvedTier->name;

        $trimmedIp = trim($hostIp);
        if (!$this->isValidHostOrIp($trimmedIp)) {
            throw new InvalidArgumentException(
                sprintf("Invalid host IP or hostname '%s' for tier '%s'.", $hostIp, $tier)
            );
        }

        $trimmedDomain = strtolower(trim($domain));
        if (!$this->isValidDomain($trimmedDomain)) {
            throw new InvalidArgumentException(sprintf("Invalid domain '%s' for tier '%s'.", $domain, $tier));
        }

        if ($sshPort < 1 || $sshPort > 65535) {
            throw new InvalidArgumentException(sprintf('SSH port must be between 1 and 65535, got %d.', $sshPort));
        }

        $trimmedUser = trim($sshUser);
        if ($trimmedUser === '' || preg_match('/^[\w.-]+$/', $trimmedUser) !== 1) {
            throw new InvalidArgumentException(sprintf("Invalid SSH username '%s'.", $sshUser));
        }

        $cleanKeyPath = $this->validateSshKeyPath($sshKeyPath);
        $cleanPasswordEnv = $this->validatePasswordEnv($sshOptions['password_env'] ?? null);
        $useSudo = $sshOptions['sudo'] ?? true;
        $cleanInstallDir = $this->validateRemoteInstallDir($sshOptions['install_dir'] ?? null);

        $this->tier = $normalizedTier;
        $this->hostIp = $trimmedIp;
        $this->domain = $trimmedDomain;
        $this->sshUser = $trimmedUser;
        $this->sshPort = $sshPort;
        $this->sshKeyPath = $cleanKeyPath;
        $this->sshPasswordEnv = $cleanPasswordEnv;
        $this->useSudo = $useSudo;
        $this->remoteInstallDir = $cleanInstallDir;
        $this->sshHostKey = $this->validateSshHostKey($sshOptions['host_key'] ?? null);
        $this->sshHostKeyFingerprint = $this->validateSshHostKeyFingerprint(
            $sshOptions['host_key_fingerprint'] ?? null
        );
        $this->sshKnownHostsPath = $this->validateSshKeyPath($sshOptions['known_hosts_path'] ?? null);
    }

    private function validateSshHostKey(?string $rawHostKey): ?string
    {
        if ($rawHostKey === null || trim($rawHostKey) === '') {
            return null;
        }
        $trimmed = trim($rawHostKey);
        if (preg_match(self::SSH_HOST_KEY_REGEX, $trimmed) !== 1) {
            throw new InvalidArgumentException('Invalid OpenSSH host public key format.');
        }

        return $trimmed;
    }

    private function validateSshHostKeyFingerprint(?string $rawFingerprint): ?string
    {
        if ($rawFingerprint === null || trim($rawFingerprint) === '') {
            return null;
        }
        $trimmed = trim($rawFingerprint);
        if (preg_match(self::SSH_FINGERPRINT_REGEX, $trimmed) !== 1) {
            throw new InvalidArgumentException(
                sprintf("Invalid SSH host key SHA256 fingerprint '%s' (expected 'SHA256:<base64>').", $rawFingerprint)
            );
        }

        return $trimmed;
    }

    private function isValidDomain(string $candidate): bool
    {
        if ($candidate === '' || str_contains($candidate, '..')) {
            return false;
        }
        $hostOnly = (string) preg_replace('/:\d+$/', '', $candidate);
        if ($hostOnly !== $candidate) {
            $portPart = (int) substr($candidate, strlen($hostOnly) + 1);
            if ($portPart < 1 || $portPart > 65535) {
                return false;
            }
        }

        return $this->isValidHostOrIp($hostOnly);
    }

    private function validateSshKeyPath(?string $rawKeyPath): ?string
    {
        if ($rawKeyPath === null) {
            return null;
        }
        if (preg_match('/[\r\n\0]/', $rawKeyPath) === 1) {
            throw new InvalidArgumentException('SSH key path contains illegal control or null characters.');
        }
        $trimmed = trim($rawKeyPath);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function validatePasswordEnv(?string $rawEnv): ?string
    {
        if ($rawEnv === null || trim($rawEnv) === '') {
            return null;
        }
        $trimmed = trim($rawEnv);
        if (preg_match(self::ENV_VAR_NAME_REGEX, $trimmed) !== 1) {
            throw new InvalidArgumentException(
                sprintf("Invalid SSH password environment variable name '%s'.", $rawEnv)
            );
        }

        return $trimmed;
    }

    private function isValidHostOrIp(string $candidate): bool
    {
        if ($candidate === '') {
            return false;
        }
        if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return strlen($candidate) <= 253
            && preg_match(self::HOSTNAME_PATTERN, $candidate) === 1;
    }

    private function validateRemoteInstallDir(?string $rawInstallDir): string
    {
        if ($rawInstallDir === null || trim($rawInstallDir) === '') {
            return '/opt/ammonly';
        }
        $trimmed = trim($rawInstallDir);
        $clean = rtrim($trimmed, '/');
        if (
            $clean === ''
            || str_contains($trimmed, '..')
            || str_contains($trimmed, '//')
            || preg_match('/\A\/[\w.\/-]{1,128}\z/', $clean) !== 1
        ) {
            throw new InvalidArgumentException(sprintf("Invalid remote install directory '%s'.", $rawInstallDir));
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tier' => $this->tier,
            'ip' => $this->hostIp,
            'domain' => $this->domain,
            'ssh_user' => $this->sshUser,
            'ssh_port' => $this->sshPort,
            'ssh_key_path' => $this->sshKeyPath,
            'ssh_password_env' => $this->sshPasswordEnv,
            'sudo' => $this->useSudo,
            'install_dir' => $this->remoteInstallDir,
            'ssh_host_key' => $this->sshHostKey,
            'ssh_host_key_fingerprint' => $this->sshHostKeyFingerprint,
            'ssh_known_hosts_path' => $this->sshKnownHostsPath,
        ];
    }
}
