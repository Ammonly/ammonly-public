<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Debugging\Domain\Model\TierDiagnosticDto;
use App\Modules\Panel\Server\Debugging\Domain\Service\Contract\TierLogDiagnosticServiceInterface;

/**
 * Diagnostic Service inspecting filesystem health, permissions, and log volumes per tier.
 *
 * @package App\Modules\Panel\Server\Debugging\Application\Service
 */
final readonly class TierLogDiagnosticService implements TierLogDiagnosticServiceInterface
{
    private const array TRACKED_FILES = [
        'php_errors.log',
        'client_errors.log',
        'js_errors.log',
        'queries.log',
        'installer.log',
    ];

    private TierStoragePathResolverInterface $pathResolver;
    private string $basePath;

    /**
     * TierLogDiagnosticService constructor.
     *
     * @param string|null $basePath Application root directory.
     * @param TierStoragePathResolverInterface|null $pathResolver Storage path resolver.
     */
    public function __construct(
        ?string $basePath = null,
        ?TierStoragePathResolverInterface $pathResolver = null
    ) {
        $this->basePath = $basePath !== null
            ? rtrim(str_replace('\\', '/', $basePath), '/')
            : dirname(__DIR__, 7);
        $this->pathResolver = $pathResolver ?? new TierStoragePathResolver();
    }

    /**
     * {@inheritdoc}
     */
    public function getTierDiagnostic(AppTier $tier): TierDiagnosticDto
    {
        $dir = $this->pathResolver->getLogsPath($this->basePath, $tier);
        $dirExists = is_dir($dir);
        $isWritable = $dirExists ? is_writable($dir) : is_writable(dirname($dir));

        $totalBytes = 0;
        $filesMeta = [];

        foreach (self::TRACKED_FILES as $file) {
            $activePath = $this->resolveActiveLogPath($dir, $file);
            $meta = $this->buildTrackedFileMetadata($file, $activePath, $isWritable);
            $totalBytes += $meta['size_bytes'];
            $filesMeta[$file] = $meta;
        }

        $checkDir = $dirExists ? $dir : dirname($dir);
        $rawFree = is_dir($checkDir) ? disk_free_space($checkDir) : false;
        $freeDisk = (int) ($rawFree !== false ? $rawFree : 0);

        return new TierDiagnosticDto(
            tier: $tier,
            logsPath: $dir,
            directoryExists: $dirExists,
            isWritable: $isWritable,
            totalLogSizeBytes: $totalBytes,
            freeDiskSpaceBytes: $freeDisk,
            logFiles: $filesMeta
        );
    }

    private function resolveActiveLogPath(string $dir, string $file): ?string
    {
        $filePath = $dir . '/' . $file;
        if (!is_link($filePath) && is_file($filePath)) {
            return $filePath;
        }

        $fallbackPath = $this->basePath . '/storage/logs/' . $file;

        return (!is_link($fallbackPath) && is_file($fallbackPath)) ? $fallbackPath : null;
    }

    /**
     * @return array{
     *     filename: string,
     *     size_bytes: int,
     *     formatted_size: string,
     *     is_writable: bool,
     *     mtime: int,
     *     formatted_date: string
     * }
     */
    private function buildTrackedFileMetadata(string $file, ?string $activePath, bool $dirWritable): array
    {
        if ($activePath === null) {
            return [
                'filename' => $file,
                'size_bytes' => 0,
                'formatted_size' => '0 B',
                'is_writable' => $dirWritable,
                'mtime' => 0,
                'formatted_date' => 'Not created yet',
            ];
        }

        $size = (int) (filesize($activePath) ?: 0);
        $mtime = (int) (filemtime($activePath) ?: 0);

        return [
            'filename' => $file,
            'size_bytes' => $size,
            'formatted_size' => TierDiagnosticDto::formatBytes($size),
            'is_writable' => is_writable($activePath),
            'mtime' => $mtime,
            'formatted_date' => $mtime > 0 ? date('Y-m-d H:i:s', $mtime) : 'N/A',
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getAllTierDiagnostics(): array
    {
        $result = [];
        foreach (AppTier::cases() as $tier) {
            $result[$tier->value] = $this->getTierDiagnostic($tier);
        }

        return $result;
    }
}
