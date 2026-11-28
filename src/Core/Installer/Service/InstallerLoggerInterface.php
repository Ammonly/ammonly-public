<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for detailed installation process logging and diagnostics.
 *
 * @package App\Core\Installer\Service
 */
interface InstallerLoggerInterface
{
    /**
     * Logs informational message.
     *
     * @param string $message Log entry text.
     * @param array<string, mixed> $context Additional structured context.
     */
    public function info(string $message, array $context = []): void;

    /**
     * Logs fine-grained debugging message.
     *
     * @param string $message Debug text.
     * @param array<string, mixed> $context Additional structured context.
     */
    public function debug(string $message, array $context = []): void;

    /**
     * Logs potential abnormality or warning message.
     *
     * @param string $message Warning text.
     * @param array<string, mixed> $context Additional structured context.
     */
    public function warning(string $message, array $context = []): void;

    /**
     * Logs failure or error message with diagnostic context.
     *
     * @param string $message Error message.
     * @param array<string, mixed> $context Exception, query, or file metadata.
     */
    public function error(string $message, array $context = []): void;

    /**
     * Logs progress step index and summary.
     *
     * @param int $current Current 0-based step index.
     * @param int $total Total number of planned steps.
     * @param string $title Step description.
     */
    public function step(int $current, int $total, string $title): void;

    /**
     * Logs SQL execution metrics for single script or dataset block.
     *
     * @param string $source File path or dataset label.
     * @param int $statementCount Total statements executed.
     * @param float $durationSec Execution time in seconds.
     */
    public function logSqlExecution(string $source, int $statementCount, float $durationSec): void;

    /**
     * Returns absolute path to target installer log file.
     */
    public function getLogFilePath(): string;

    /**
     * Checks whether verbose mode is active.
     */
    public function isVerbose(): bool;

    /**
     * Enables or disables verbose CLI output.
     */
    public function setVerbose(bool $verbose): void;
}
