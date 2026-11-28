<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Infrastructure;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Contract\ShellCommandRunnerInterface;
use App\Core\Installer\InstallerException;
use App\Core\Installer\Service\InstallerFileSystemHelper;

/**
 * Native proc_open implementation of ShellCommandRunnerInterface avoiding shell injection and pipe deadlocks.
 */
final readonly class NativeShellCommandRunner implements ShellCommandRunnerInterface
{
    private const int CHUNK_SIZE = 8192;

    public function run(array $command, array $env = [], ?string $cwd = null, ?string $stdin = null): array
    {
        if ($command === []) {
            throw new InstallerException('Cannot execute an empty command vector.');
        }

        $mergedEnv = null;
        if ($env !== []) {
            $baseEnv = getenv();
            $mergedEnv = array_merge(is_array($baseEnv) ? $baseEnv : [], $env);
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return $this->runWindowsProcess($command, $mergedEnv, $cwd, $stdin);
        }

        return $this->runPosixProcess($command, $mergedEnv, $cwd, $stdin);
    }

    /**
     * @param list<string>               $command
     * @param array<string, string>|null $mergedEnv
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runWindowsProcess(array $command, ?array $mergedEnv, ?string $cwd, ?string $stdin): array
    {
        $stdoutFile = tmpfile();
        $stderrFile = tmpfile();
        if (!is_resource($stdoutFile) || !is_resource($stderrFile)) {
            if (is_resource($stdoutFile)) {
                fclose($stdoutFile);
            }
            if (is_resource($stderrFile)) {
                fclose($stderrFile);
            }
            throw new InstallerException('Failed to allocate temporary capture streams for child process.');
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => $stdoutFile, 2 => $stderrFile];
        $pipes = [];
        $process = InstallerFileSystemHelper::invokeQuietly(
            static function () use ($command, $descriptors, &$pipes, $cwd, $mergedEnv): mixed {
                return proc_open($command, $descriptors, $pipes, $cwd, $mergedEnv);
            }
        );

        if (!is_resource($process)) {
            fclose($stdoutFile);
            fclose($stderrFile);

            return [
                'exitCode' => 127,
                'stdout' => '',
                'stderr' => 'Failed to spawn process: ' . $command[0],
            ];
        }

        try {
            if ($stdin !== null && $stdin !== '' && isset($pipes[0]) && is_resource($pipes[0])) {
                $this->writeAllToPipe($pipes[0], $stdin);
            }
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            $exitCode = proc_close($process);
            rewind($stdoutFile);
            rewind($stderrFile);
            $stdout = (string) stream_get_contents($stdoutFile);
            $stderr = (string) stream_get_contents($stderrFile);
        } finally {
            fclose($stdoutFile);
            fclose($stderrFile);
        }

        return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @param list<string>               $command
     * @param array<string, string>|null $mergedEnv
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runPosixProcess(array $command, ?array $mergedEnv, ?string $cwd, ?string $stdin): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $process = InstallerFileSystemHelper::invokeQuietly(
            static function () use ($command, $descriptors, &$pipes, $cwd, $mergedEnv): mixed {
                return proc_open($command, $descriptors, $pipes, $cwd, $mergedEnv);
            }
        );

        if (!is_resource($process)) {
            return [
                'exitCode' => 127,
                'stdout' => '',
                'stderr' => 'Failed to spawn process: ' . $command[0],
            ];
        }

        [$stdout, $stderr] = $this->drainPosixPipes($pipes, $stdin);
        $exitCode = proc_close($process);

        return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * Concurrently writes STDIN and drains STDOUT/STDERR via non-blocking stream_select to prevent OS pipe deadlocks.
     *
     * @param array<int, resource> $pipes
     * @return array{0: string, 1: string}
     */
    private function drainPosixPipes(array $pipes, ?string $stdin): array
    {
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdinOpen = false;
        $stdinPayload = $stdin ?? '';
        $stdinOffset = 0;
        $stdinLen = strlen($stdinPayload);

        if ($stdinLen > 0) {
            stream_set_blocking($pipes[0], false);
            $stdinOpen = true;
        } else {
            fclose($pipes[0]);
        }

        $stdout = '';
        $stderr = '';
        $openReaders = [1 => $pipes[1], 2 => $pipes[2]];

        while ($openReaders !== [] || $stdinOpen) {
            $read = array_values($openReaders);
            $write = $this->buildSelectWriteStreams($stdinOpen, $pipes[0]);
            $except = null;
            set_error_handler(static fn(): bool => true);
            try {
                $selected = stream_select($read, $write, $except, 0, 200_000);
            } finally {
                restore_error_handler();
            }
            if ($selected === false) {
                break;
            }
            if ($stdinOpen && is_array($write) && $write !== []) {
                $stdinOpen = $this->pumpNonBlockingStdin($pipes[0], $stdinPayload, $stdinOffset, $stdinLen);
            }
            $this->drainReadableStreams($read, $openReaders, $pipes, $stdout, $stderr);
        }

        if ($stdinOpen) {
            fclose($pipes[0]);
        }
        foreach ($openReaders as $stream) {
            fclose($stream);
        }

        return [$stdout, $stderr];
    }

    /**
     * @param resource $pipe
     * @return list<resource>|null
     */
    private function buildSelectWriteStreams(bool $stdinOpen, mixed $pipe): ?array
    {
        return $stdinOpen ? [$pipe] : null;
    }

    /** @param resource $pipe */
    private function pumpNonBlockingStdin(mixed $pipe, string $payload, int &$offset, int $totalLen): bool
    {
        $chunk = substr($payload, $offset, self::CHUNK_SIZE);
        $written = InstallerFileSystemHelper::invokeQuietly(static fn(): int|false => fwrite($pipe, $chunk));
        if ($written === false || $written === 0) {
            fclose($pipe);
            return false;
        }
        $offset += $written;
        if ($offset >= $totalLen) {
            fclose($pipe);
            return false;
        }

        return true;
    }

    /**
     * @param list<resource>       $ready
     * @param array<int, resource> $openReaders
     * @param array<int, resource> $pipes
     */
    private function drainReadableStreams(
        array $ready,
        array &$openReaders,
        array $pipes,
        string &$stdout,
        string &$stderr,
    ): void {
        foreach ($ready as $stream) {
            $chunk = fread($stream, self::CHUNK_SIZE);
            if (is_string($chunk) && $chunk !== '') {
                if ($stream === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }
            if ($chunk === false || feof($stream)) {
                $key = $stream === $pipes[1] ? 1 : 2;
                fclose($stream);
                unset($openReaders[$key]);
            }
        }
    }

    /** @param resource $pipe */
    private function writeAllToPipe(mixed $pipe, string $payload): void
    {
        $len = strlen($payload);
        $offset = 0;
        while ($offset < $len) {
            $written = InstallerFileSystemHelper::invokeQuietly(
                static fn(): int|false => fwrite($pipe, substr($payload, $offset))
            );
            if ($written === false || $written === 0) {
                break;
            }
            $offset += $written;
        }
    }
}
