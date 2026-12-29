<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Diagnostic health status regarding log directories, file permissions, and storage capacity.
 *
 * @package App\Modules\Panel\Server\Debugging\Domain\Model
 */
final readonly class TierDiagnosticDto
{
    /**
     * TierDiagnosticDto constructor.
     *
     * @param AppTier $tier Target tier.
     * @param string $logsPath Physical filesystem directory for logs.
     * @param bool $directoryExists Whether the logs directory exists.
     * @param bool $isWritable Whether PHP process can write to the directory.
     * @param int $totalLogSizeBytes Total accumulated bytes of log files.
     * @param int $freeDiskSpaceBytes Free disk space on partition in bytes.
     * @param array<string, array<string, mixed>> $logFiles Metadata of individual log files.
     */
    public function __construct(
        public AppTier $tier,
        public string $logsPath,
        public bool $directoryExists,
        public bool $isWritable,
        public int $totalLogSizeBytes,
        public int $freeDiskSpaceBytes,
        public array $logFiles = []
    ) {
    }

    /**
     * Formats bytes into human-readable representation (KB, MB, GB).
     *
     * @param int $bytes Byte count.
     * @return string Formatted string.
     */
    public static function formatBytes(int $bytes): string
    {
        return match (true) {
            $bytes < 1024 => $bytes . ' B',
            $bytes < 1048576 => round($bytes / 1024, 1) . ' KB',
            $bytes < 1073741824 => round($bytes / 1048576, 2) . ' MB',
            default => round($bytes / 1073741824, 2) . ' GB',
        };
    }

    /**
     * Serializes diagnostic metrics into associative array for API responses and Twig views.
     *
     * @return array<string, mixed> Serialized data.
     */
    public function toArray(): array
    {
        [$statusClass, $statusLabel] = $this->resolveStatusMeta();

        return [
            'tier' => $this->tier->value,
            'tier_name' => $this->tier->name,
            'logs_path' => $this->logsPath,
            'directory_exists' => $this->directoryExists,
            'is_writable' => $this->isWritable,
            'total_size_bytes' => $this->totalLogSizeBytes,
            'formatted_total_size' => self::formatBytes($this->totalLogSizeBytes),
            'free_disk_bytes' => $this->freeDiskSpaceBytes,
            'formatted_free_disk' => self::formatBytes($this->freeDiskSpaceBytes),
            'status_class' => $statusClass,
            'status_label' => $statusLabel,
            'log_files' => $this->logFiles,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveStatusMeta(): array
    {
        if (!$this->isWritable) {
            return ['badge bg-danger-subtle text-danger', 'Read-Only (Not Writable)'];
        }

        return $this->directoryExists
            ? ['badge bg-success-subtle text-success', 'Healthy (Writable)']
            : ['badge bg-info-subtle text-info', 'Ready (Creatable)'];
    }
}
