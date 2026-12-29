<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Driver;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Panel\System\Pdf\Domain\Exception\PdfRenderingException;
use PDO;

/**
 * Handles Chromium CLI process execution, stream pipes, and isolated environment variables.
 */
final readonly class ChromiumProcessExecutor
{
    /**
     * Minimal allowlist of OS environment variables permitted in the spawned Chromium process.
     */
    private const array ENV_ALLOWLIST = [
        'PATH',
        'FONTCONFIG_PATH',
        'LANG',
        'LC_ALL',
        'SYSTEMROOT',
        'WINDIR',
    ];

    public function __construct(
        private ?PDO $pdo = null,
    ) {
    }

    /**
     * Builds argument array for direct shell-free Chromium execution via proc_open(array).
     *
     * @return list<string>
     */
    public function buildCliArgs(string $binary, string $pdfFile, string $htmlFile, string $userDataDir): array
    {
        $budgetMs = RuntimeSettingResolver::getInt('pdf.chromium_virtual_time_budget_ms', $this->pdo, null, 30000);
        $args = [$binary, '--headless=new', '--disable-gpu'];
        if ($this->isNoSandboxEnabled()) {
            $args[] = '--no-sandbox';
        }

        return array_merge($args, [
            '--disable-dev-shm-usage',
            '--disable-software-rasterizer',
            '--no-first-run',
            '--no-default-browser-check',
            '--disable-local-file-access',
            '--disable-javascript',
            '--host-resolver-rules=MAP * ~NOTFOUND',
            '--disable-remote-fonts',
            '--disable-background-networking',
            '--disable-sync',
            '--dns-prefetch-disable',
            "--user-data-dir={$userDataDir}",
            "--data-path={$userDataDir}",
            "--disk-cache-dir={$userDataDir}",
            '--run-all-compositor-stages-before-draw',
            "--virtual-time-budget={$budgetMs}",
            '--print-to-pdf-no-header',
            "--print-to-pdf={$pdfFile}",
            $htmlFile,
        ]);
    }

    /**
     * Builds execution command string for legacy callers/diagnostics.
     */
    public function buildCliCommand(string $binary, string $pdfFile, string $htmlFile, string $userDataDir): string
    {
        $args = $this->buildCliArgs($binary, $pdfFile, $htmlFile, $userDataDir);

        return implode(' ', array_map('escapeshellarg', $args));
    }

    /**
     * Builds a sanitized environment dictionary containing only safe OS paths and isolated temp directories.
     *
     * @param string $cwd Isolated temporary working directory.
     * @return array<string, string> Sanitized environment variables.
     */
    public function buildIsolatedEnvironment(string $cwd): array
    {
        $env = [
            'HOME'            => $cwd,
            'TMPDIR'          => $cwd,
            'XDG_CONFIG_HOME' => $cwd,
            'XDG_CACHE_HOME'  => $cwd,
            'XDG_DATA_HOME'   => $cwd,
        ];

        foreach (self::ENV_ALLOWLIST as $key) {
            $val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
            if (is_string($val) && $val !== '') {
                $env[$key] = $val;
            }
        }

        return $env;
    }

    /**
     * Executes process with non-blocking piped streams, wall-clock timeout, and exit status validation.
     *
     * @param string|list<string> $cmd
     */
    public function executeProcess(string|array $cmd, string $cwd, int $timeoutSeconds = 30): void
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $env = $this->buildIsolatedEnvironment($cwd);

        set_error_handler(static fn(): bool => true);
        try {
            $process = proc_open($cmd, $descriptors, $pipes, $cwd, $env);
        } finally {
            restore_error_handler();
        }
        if (!is_resource($process)) {
            throw new PdfRenderingException('Unable to spawn Chromium process via proc_open.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        [$stdout, $stderr, $timedOut] = $this->drainPipesWithTimeout($process, $pipes[1], $pipes[2], $timeoutSeconds);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($timedOut) {
            throw new PdfRenderingException('Chromium process timed out and was terminated.');
        }
        if ($exitCode !== 0 && !str_contains($stdout, 'bytes written to file')) {
            $errDetail = trim($stderr) !== '' ? trim($stderr) : "Exit code: {$exitCode}";
            throw new PdfRenderingException("Chromium exited with error: {$errDetail}");
        }
    }

    /**
     * @param resource $process
     * @param resource $stdoutPipe
     * @param resource $stderrPipe
     * @return array{0: string, 1: string, 2: bool}
     */
    private function drainPipesWithTimeout(
        mixed $process,
        mixed $stdoutPipe,
        mixed $stderrPipe,
        int $timeoutSeconds
    ): array {
        $buffers = [1 => '', 2 => ''];
        $deadline = microtime(true) + max(1, $timeoutSeconds);
        $open = [1 => $stdoutPipe, 2 => $stderrPipe];

        while ($open !== []) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                proc_terminate($process);
                return [$buffers[1], $buffers[2], true];
            }
            $read = array_values($open);
            $write = null;
            $except = null;
            $sec = (int) floor($remaining);
            $usec = max(10_000, (int) (($remaining - $sec) * 1_000_000));
            if (stream_select($read, $write, $except, $sec, $usec) === false) {
                break;
            }
            $this->consumeReadyPipes($read, $open, $buffers);
        }

        return [$buffers[1], $buffers[2], false];
    }

    /**
     * @param list<resource>        $ready
     * @param array<int, resource>  $open
     * @param array<int, string>    $buffers
     */
    private function consumeReadyPipes(array $ready, array &$open, array &$buffers): void
    {
        foreach ($ready as $pipe) {
            $key = array_search($pipe, $open, true);
            if ($key === false) {
                continue;
            }
            $chunk = fread($pipe, 8192);
            if ($chunk === false || $chunk === '') {
                if (feof($pipe)) {
                    unset($open[$key]);
                }
                continue;
            }
            $buffers[$key] .= $chunk;
        }
    }

    /**
     * Recursively cleans up temporary directory inside sys_get_temp_dir() without following symlinks.
     */
    public function cleanupDirectory(string $dir): void
    {
        $realDir = $this->resolveSafeTempDir($dir);
        if ($realDir === null) {
            return;
        }

        $files = scandir($realDir);
        if (is_array($files)) {
            $this->deleteDirectoryEntries($realDir, $files);
        }
        if (is_dir($realDir)) {
            rmdir($realDir);
        }
    }

    private function resolveSafeTempDir(string $dir): ?string
    {
        $tmpRoot = realpath(sys_get_temp_dir());
        $realDir = realpath($dir);
        if ($tmpRoot === false || $realDir === false || !is_dir($realDir) || is_link($dir)) {
            return null;
        }
        $normalizedRoot = rtrim($tmpRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return (str_starts_with($realDir . DIRECTORY_SEPARATOR, $normalizedRoot) && $realDir !== $tmpRoot)
            ? $realDir
            : null;
    }

    /** @param list<string> $entries */
    private function deleteDirectoryEntries(string $realDir, array $entries): void
    {
        foreach ($entries as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $itemPath = $realDir . DIRECTORY_SEPARATOR . $file;
            if (is_link($itemPath) || !is_dir($itemPath)) {
                unlink($itemPath);
            } else {
                $this->cleanupDirectory($itemPath);
            }
        }
    }

    /**
     * Checks whether CHROMIUM_NO_SANDBOX is explicitly enabled via environment configuration.
     */
    private function isNoSandboxEnabled(): bool
    {
        $raw = $_ENV['CHROMIUM_NO_SANDBOX']
            ?? $_SERVER['CHROMIUM_NO_SANDBOX']
            ?? getenv('CHROMIUM_NO_SANDBOX');

        if (!is_string($raw) && !is_bool($raw) && !is_int($raw)) {
            return false;
        }

        $normalized = strtolower(trim((string) $raw));

        return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
    }
}
