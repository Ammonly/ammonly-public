<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Abstraction for executing host shell commands (Docker, OpenSSL, Certbot, SSH/SCP, UFW)
 * deterministically across interactive and automated installation workflows.
 */
interface ShellCommandRunnerInterface
{
    /**
     * Executes a shell command with optional environment overrides, working directory, and STDIN payload.
     *
     * @param list<string>          $command Argument vector (escaped safely by implementation).
     * @param array<string, string> $env     Additional environment variables (e.g. SSHPASS).
     * @param string|null           $cwd     Working directory, or null for current process directory.
     * @param string|null           $stdin   Optional payload piped to standard input before closing STDIN.
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public function run(array $command, array $env = [], ?string $cwd = null, ?string $stdin = null): array;
}
