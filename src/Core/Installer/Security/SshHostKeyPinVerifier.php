<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Contract\ShellCommandRunnerInterface;
use App\Core\Installer\Dto\InstallNodeSpecDto;
use App\Core\Installer\Infrastructure\NativeShellCommandRunner;
use App\Core\Installer\InstallerException;
use App\Core\Installer\Service\InstallerFileSystemHelper;

/**
 * Enforces strict OpenSSH host-key verification (`StrictHostKeyChecking=yes`) for distributed node provisioning.
 *
 * Supports explicit OpenSSH public keys (`ssh_host_key`), constant-time verified `SHA256:` host-key fingerprints
 * (`ssh_host_key_fingerprint` via `ssh-keyscan`), explicit `known_hosts` files (`ssh_known_hosts_path`), and
 * system/operator `~/.ssh/known_hosts` fallback without blind TOFU (`accept-new`).
 */
final readonly class SshHostKeyPinVerifier
{
    private ShellCommandRunnerInterface $commandRunner;

    public function __construct(?ShellCommandRunnerInterface $commandRunner = null)
    {
        $this->commandRunner = $commandRunner ?? new NativeShellCommandRunner();
    }

    /**
     * Resolves OpenSSH `-o` flags enforcing `StrictHostKeyChecking=yes` and optional ephemeral cleanup path.
     *
     * @return array{options: list<string>, cleanupDir: ?string}
     */
    public function prepareHostKeyOptions(InstallNodeSpecDto $node): array
    {
        if ($node->sshHostKey !== null) {
            return $this->buildFromInlineHostKey($node, $node->sshHostKey);
        }
        if ($node->sshHostKeyFingerprint !== null) {
            return $this->buildFromPinnedFingerprint($node, $node->sshHostKeyFingerprint);
        }

        return $node->sshKnownHostsPath !== null
            ? $this->buildFromKnownHostsFile($node->sshKnownHostsPath)
            : ['options' => ['-o', 'StrictHostKeyChecking=yes'], 'cleanupDir' => null];
    }

    public static function computeOpenSshSha256Fingerprint(string $base64PublicKeyBlob): string
    {
        $raw = base64_decode(trim($base64PublicKeyBlob), true);
        if (!is_string($raw) || $raw === '') {
            throw new InstallerException('Invalid base64 payload in OpenSSH host public key.');
        }

        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $raw, true)), '=');
    }

    /** @return array{options: list<string>, cleanupDir: string} */
    private function buildFromInlineHostKey(InstallNodeSpecDto $node, string $hostKey): array
    {
        $parts = preg_split('/\s+/', trim($hostKey));
        $keyType = is_array($parts) ? ($parts[0] ?? '') : '';
        $keyBlob = is_array($parts) ? ($parts[1] ?? '') : '';
        if ($keyType === '' || $keyBlob === '') {
            throw new InstallerException(sprintf("Malformed ssh_host_key configured for tier '%s'.", $node->tier));
        }

        $actualFp = self::computeOpenSshSha256Fingerprint($keyBlob);
        if (
            $node->sshHostKeyFingerprint !== null
            && !hash_equals(rtrim($node->sshHostKeyFingerprint, '='), rtrim($actualFp, '='))
        ) {
            throw new InstallerException(sprintf(
                "Configured ssh_host_key for tier '%s' (%s) does not match ssh_host_key_fingerprint (got %s).",
                $node->tier,
                $node->hostIp,
                $actualFp
            ));
        }

        return $this->writeEphemeralKnownHosts($node, $keyType, $keyBlob);
    }

    /** @return array{options: list<string>, cleanupDir: string} */
    private function buildFromPinnedFingerprint(InstallNodeSpecDto $node, string $expectedFingerprint): array
    {
        $scanCmd = ['ssh-keyscan', '-T', '5', '-p', (string) $node->sshPort, '--', $node->hostIp];
        $res = $this->commandRunner->run($scanCmd);
        if ($res['exitCode'] !== 0 || trim($res['stdout']) === '') {
            $detail = trim($res['stderr'] ?: $res['stdout']);
            throw new InstallerException(sprintf(
                "Failed to scan SSH host key from '%s:%d' for tier '%s'%s",
                $node->hostIp,
                $node->sshPort,
                $node->tier,
                $detail !== '' ? (': ' . $detail) : '.'
            ));
        }

        $normalizedExpected = rtrim(trim($expectedFingerprint), '=');
        $observed = [];
        foreach (preg_split('/\r?\n/', $res['stdout']) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $tokens = preg_split('/\s+/', $trimmed);
            if (!is_array($tokens) || count($tokens) < 3) {
                continue;
            }
            $keyType = $tokens[1];
            $keyBlob = $tokens[2];
            $actualFp = self::computeOpenSshSha256Fingerprint($keyBlob);
            $observed[] = $keyType . '=' . $actualFp;
            if (hash_equals($normalizedExpected, rtrim($actualFp, '='))) {
                return $this->writeEphemeralKnownHosts($node, $keyType, $keyBlob);
            }
        }

        throw new InstallerException(sprintf(
            "SSH host key fingerprint mismatch for tier '%s' (%s:%d): expected %s, observed [%s].",
            $node->tier,
            $node->hostIp,
            $node->sshPort,
            $expectedFingerprint,
            implode(', ', $observed)
        ));
    }

    /** @return array{options: list<string>, cleanupDir: null} */
    private function buildFromKnownHostsFile(string $knownHostsPath): array
    {
        if (!is_file($knownHostsPath) || !is_readable($knownHostsPath)) {
            throw new InstallerException(
                sprintf("Configured SSH known_hosts file not found or unreadable: '%s'.", $knownHostsPath)
            );
        }

        return [
            'options' => ['-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=' . $knownHostsPath],
            'cleanupDir' => null,
        ];
    }

    /** @return array{options: list<string>, cleanupDir: string} */
    private function writeEphemeralKnownHosts(InstallNodeSpecDto $node, string $keyType, string $keyBlob): array
    {
        $dir = InstallerFileSystemHelper::createPrivateTempDir('ammonly_kh_' . $node->tier . '_');
        $file = $dir . '/known_hosts';
        $bracketed = '[' . $node->hostIp . ']:' . $node->sshPort;
        $entries = [$bracketed . ' ' . $keyType . ' ' . $keyBlob];
        if ($node->sshPort === 22) {
            $entries[] = $node->hostIp . ' ' . $keyType . ' ' . $keyBlob;
        }
        InstallerFileSystemHelper::writeSecretFile($file, implode("\n", $entries) . "\n", 0600);

        return [
            'options' => ['-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=' . $file],
            'cleanupDir' => $dir,
        ];
    }
}
