<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Importer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use ZipArchive;

/**
 * Validates ZIP magic bytes, entry count, streamed uncompressed byte limits, compression ratios,
 * symlinks, and Zip-Slip vectors via `ZipSecurityGuard`, extracts into an isolated temporary folder,
 * and cleans up without `@` error suppression.
 */
final readonly class JoomlaTemplateArchiveExtractor
{
    public const int MAX_ZIP_BYTES = 26_214_400;
    public const int MAX_ENTRIES = 2_500;
    private const int CHUNK_BYTES = 65_536;
    private const float MAX_COMPRESSION_RATIO = 100.0;
    private const int RATIO_CHECK_MIN_BYTES = 1_048_576;

    private ZipSecurityGuard $zipGuard;

    public function __construct(
        ?ZipSecurityGuard $zipGuard = null,
        private int $maxEntries = self::MAX_ENTRIES,
        private int $maxUncompressedBytes = self::MAX_ZIP_BYTES,
    ) {
        $this->zipGuard = $zipGuard ?? new ZipSecurityGuard($this->maxEntries, $this->maxUncompressedBytes);
    }

    public function validateAndExtract(string $zipPath, string $tempDir): string
    {
        $this->assertValidZipFileHeader($zipPath);
        SafeDirectory::ensure($tempDir, 0750);

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new TemplatePackageImportException('Unable to open ZIP archive for extraction.');
        }

        $zipOpen = true;
        try {
            $this->assertSafeOpenArchiveEntries($zip, $zipOpen);
            $this->extractValidatedEntries($zip, $tempDir);
        } finally {
            if ($zipOpen) {
                $zip->close();
            }
        }

        return $this->locatePackageRoot($tempDir);
    }

    public function cleanup(string $tempDir, string $zipPath): void
    {
        if (is_dir($tempDir) && !is_link($tempDir)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            /** @var SplFileInfo $item */
            foreach ($items as $item) {
                $path = $item->getPathname();
                if ($item->isDir() && !$item->isLink()) {
                    $this->removeDirectorySafe($path);
                } else {
                    $this->unlinkFileSafe($path);
                }
            }
            $this->removeDirectorySafe($tempDir);
        }
        if ($zipPath !== '' && (file_exists($zipPath) || is_link($zipPath)) && !is_dir($zipPath)) {
            $this->unlinkFileSafe($zipPath);
        }
    }

    private function locatePackageRoot(string $tempDir): string
    {
        if (is_file($tempDir . '/templateDetails.xml')) {
            return $tempDir;
        }
        foreach (glob($tempDir . '/*/templateDetails.xml') ?: [] as $candidate) {
            if (is_file($candidate)) {
                return dirname($candidate);
            }
        }
        throw new TemplatePackageImportException('Missing templateDetails.xml in Joomla template package.');
    }

    private function assertValidZipFileHeader(string $zipPath): void
    {
        if (is_link($zipPath) || !is_file($zipPath) || !is_readable($zipPath)) {
            throw new TemplatePackageImportException('Uploaded template archive is missing or unreadable.', 400);
        }
        $size = filesize($zipPath);
        if ($size === false || $size < 22 || $size > self::MAX_ZIP_BYTES) {
            throw new TemplatePackageImportException('Template archive size is invalid or exceeds 25 MB limit.', 422);
        }
        $fh = fopen($zipPath, 'rb');
        $magic = $fh !== false ? (string) fread($fh, 4) : '';
        if ($fh !== false) {
            fclose($fh);
        }
        if (!str_starts_with($magic, "PK\x03\x04") && !str_starts_with($magic, "PK\x05\x06")) {
            throw new TemplatePackageImportException('Uploaded file is not a valid ZIP archive (magic byte mismatch).');
        }
    }

    private function assertSafeOpenArchiveEntries(ZipArchive $zip, bool &$zipOpen): void
    {
        if ($zip->numFiles > $this->maxEntries) {
            throw new TemplatePackageImportException(
                sprintf('Archive exceeds maximum allowed entry count (%d > %d).', $zip->numFiles, $this->maxEntries)
            );
        }

        $declaredTotal = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $this->assertSingleEntryMetadataSafe($zip, $i, $stat, $declaredTotal, $zipOpen);
        }
    }

    /** @param array<string, mixed> $stat */
    private function assertSingleEntryMetadataSafe(
        ZipArchive $zip,
        int $index,
        array $stat,
        int &$declaredTotal,
        bool &$zipOpen,
    ): void {
        $name = (string) ($stat['name'] ?? '');
        try {
            $this->zipGuard->assertSafeEntryName($name);
            $this->zipGuard->assertNotSymlinkEntry($zip, $index, $name);
        } catch (UpdaterException $e) {
            if (str_contains($e->getMessage(), 'symlink')) {
                $zipOpen = false;
            }
            throw new TemplatePackageImportException($e->getMessage(), 422);
        }

        $size = max(0, (int) ($stat['size'] ?? 0));
        $compSize = max(0, (int) ($stat['comp_size'] ?? 0));
        $this->assertCompressionRatioSafe($size, $compSize);

        $declaredTotal += $size;
        if ($declaredTotal > $this->maxUncompressedBytes) {
            throw new TemplatePackageImportException('Archive exceeds uncompressed size limit (Zip Bomb blocked).');
        }
    }

    private function extractValidatedEntries(ZipArchive $zip, string $tempDir): void
    {
        $actualTotalBytes = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $rawName = (string) ($stat['name'] ?? '');
            if ($rawName === '' || str_ends_with($rawName, '/')) {
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', $rawName), '/');
            $target = JoomlaLayoutSecuritySanitizer::resolveAndPrepareWritablePath($tempDir, $rel, 0750);
            $compSize = max(0, (int) ($stat['comp_size'] ?? 0));
            $this->streamSingleEntryToTarget($zip, $i, $target, $compSize, $actualTotalBytes);
        }
    }

    private function streamSingleEntryToTarget(
        ZipArchive $zip,
        int $index,
        string $target,
        int $compSize,
        int &$actualTotalBytes,
    ): void {
        $stream = $zip->getStreamIndex($index);
        if ($stream === false) {
            throw new TemplatePackageImportException('Unable to read entry stream from ZIP archive.');
        }

        $out = fopen($target, 'wb');
        if ($out === false) {
            fclose($stream);
            throw new TemplatePackageImportException('Unable to write extracted template archive file.');
        }

        $entryBytes = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::CHUNK_BYTES);
                if ($chunk === false) {
                    throw new TemplatePackageImportException('Failed while reading ZIP entry stream.');
                }
                if ($chunk === '') {
                    continue;
                }
                $len = strlen($chunk);
                $entryBytes += $len;
                $actualTotalBytes += $len;
                if ($actualTotalBytes > $this->maxUncompressedBytes) {
                    throw new TemplatePackageImportException(
                        'Archive exceeds uncompressed size limit (Zip Bomb blocked).'
                    );
                }
                $this->assertCompressionRatioSafe($entryBytes, $compSize);
                if (fwrite($out, $chunk) === false) {
                    throw new TemplatePackageImportException('Failed while writing extracted template file.');
                }
            }
        } catch (TemplatePackageImportException $e) {
            fclose($out);
            $this->unlinkFileSafe($target);
            throw $e;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            fclose($stream);
        }
    }

    private function assertCompressionRatioSafe(int $uncompressedBytes, int $compressedBytes): void
    {
        if (
            $uncompressedBytes >= self::RATIO_CHECK_MIN_BYTES
            && $compressedBytes > 0
            && ($uncompressedBytes / $compressedBytes) > self::MAX_COMPRESSION_RATIO
        ) {
            throw new TemplatePackageImportException(
                'Archive entry exceeds safe compression ratio limit (Zip Bomb blocked).'
            );
        }
    }

    private function removeDirectorySafe(string $dirPath): void
    {
        if (is_dir($dirPath) && !rmdir($dirPath)) {
            error_log('[JoomlaTemplateArchiveExtractor] Failed to remove directory: ' . $dirPath);
        }
    }

    private function unlinkFileSafe(string $filePath): void
    {
        if ((file_exists($filePath) || is_link($filePath)) && !unlink($filePath)) {
            error_log('[JoomlaTemplateArchiveExtractor] Failed to unlink file: ' . $filePath);
        }
    }
}
