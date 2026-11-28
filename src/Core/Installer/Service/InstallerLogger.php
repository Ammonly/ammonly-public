<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Robust filesystem logger for installer diagnostics, abnormalities, and SQL metrics.
 *
 * @package App\Core\Installer\Service
 */
final class InstallerLogger implements InstallerLoggerInterface
{
    private string $logFilePath;

    public function __construct(
        private readonly string $rootDir,
        private bool $verbose = false,
        ?string $customLogFilePath = null
    ) {
        $this->logFilePath = $customLogFilePath ?? ($this->rootDir . '/storage/logs/installer.log');
        $this->ensureLogDirectoryExists();
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    public function debug(string $message, array $context = []): void
    {
        $this->write('DEBUG', $message, $context);
        if ($this->verbose) {
            echo "    [DEBUG] {$message}\n";
        }
    }

    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
        echo "  [WARNING] {$message}\n";
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
        fwrite(STDERR, "  [ERROR] {$message}\n");
        if (!empty($context['statement'])) {
            $snippet = substr(trim((string) $context['statement']), 0, 300);
            fwrite(STDERR, "          Statement: {$snippet}...\n");
        }
    }

    public function step(int $current, int $total, string $title): void
    {
        $formatted = InstallationProgressReporter::format($current, $total, $title);
        $this->write('STEP', sprintf("[%d/%d] %s", $current, $total, $title));
        echo $formatted;
    }

    public function logSqlExecution(string $source, int $statementCount, float $durationSec): void
    {
        $basename = basename($source);
        $msg = sprintf("Executed %d SQL statements from '%s' in %.3fs", $statementCount, $basename, $durationSec);
        $this->write('SQL', $msg, ['source' => $source, 'count' => $statementCount, 'duration' => $durationSec]);

        if ($this->verbose) {
            printf("    [SQL] %s\n", $msg);
        }
    }

    public function getLogFilePath(): string
    {
        return $this->logFilePath;
    }

    public function isVerbose(): bool
    {
        return $this->verbose;
    }

    public function setVerbose(bool $verbose): void
    {
        $this->verbose = $verbose;
    }

    /** Truncates the diagnostic log file so repeated reinstalls do not accumulate unbounded history. */
    public function truncate(): void
    {
        $this->ensureLogDirectoryExists();
        InstallerFileSystemHelper::invokeQuietly(fn(): int|false => file_put_contents($this->logFilePath, '', LOCK_EX));
    }

    /**
     * Writes formatted log entry to target log file.
     *
     * @param string $level Log level (INFO, DEBUG, WARNING, ERROR, SQL, STEP).
     * @param string $message Main entry text.
     * @param array<string, mixed> $context Additional structured attributes.
     */
    private function write(string $level, string $message, array $context = []): void
    {
        $now = microtime(true);
        $micro = sprintf("%03d", (int) (($now - floor($now)) * 1000));
        $timestamp = date('Y-m-d H:i:s', (int) $now) . '.' . $micro;

        $contextStr = '';
        if (!empty($context)) {
            $cleanContext = $context;
            unset($cleanContext['statement']);
            if (!empty($cleanContext)) {
                $contextStr = ' ' . json_encode($cleanContext, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        $entry = sprintf("[%s] [%-7s] %s%s\n", $timestamp, strtoupper($level), $message, $contextStr);

        if (!empty($context['statement'])) {
            $entry .= "  | Statement: " . trim((string) $context['statement']) . "\n";
        }

        InstallerFileSystemHelper::safeAppendFile($this->logFilePath, $entry);
    }

    private function ensureLogDirectoryExists(): void
    {
        $dir = dirname($this->logFilePath);
        if (!is_dir($dir)) {
            InstallerFileSystemHelper::invokeQuietly(static fn(): bool => mkdir($dir, 0750, true));
        }
    }
}
