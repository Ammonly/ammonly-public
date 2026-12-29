<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * High-performance reverse chunk reader for large log files.
 *
 * Employs backward fseek buffering to extract the newest log lines or entries from EOF
 * without loading the entire multi-megabyte file into memory.
 *
 * @package App\Modules\Panel\Server\Debugging\Application\Service
 */
final class ReverseLogFileReader
{
    public const int DEFAULT_CHUNK_SIZE = 65536; // 64 KB
    public const int MAX_BYTES_SCAN = 10485760;   // 10 MB limit for safety
    public const string ENTRY_DELIMITER = "--------------------------------------------------";

    /**
     * Reads the newest entries from file, scanning backwards until entry limit is met.
     *
     * @param string $filePath Full path to target log file.
     * @param int $maxEntries Maximum number of full log entries to extract.
     * @param int $chunkSize Buffer size per seek step.
     * @return array<int, string> List of raw entry strings in reverse chronological order (newest first).
     */
    public function readLastEntries(
        string $filePath,
        int $maxEntries = 100,
        int $chunkSize = self::DEFAULT_CHUNK_SIZE
    ): array {
        $fileSize = $this->resolveReadableFileSize($filePath);
        if ($fileSize <= 0) {
            return [];
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            return [];
        }

        try {
            return $this->extractEntriesBackwards($handle, $fileSize, $maxEntries, $chunkSize);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Reads the newest raw lines from file backwards.
     *
     * @param string $filePath Full path to target log file.
     * @param int $maxLines Maximum line count.
     * @param int $chunkSize Buffer chunk size.
     * @return array<int, string> Lines from newest to oldest.
     */
    public function readLastLines(
        string $filePath,
        int $maxLines = 200,
        int $chunkSize = self::DEFAULT_CHUNK_SIZE
    ): array {
        $fileSize = $this->resolveReadableFileSize($filePath);
        if ($fileSize <= 0) {
            return [];
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            return [];
        }

        try {
            return $this->extractLinesBackwards($handle, $fileSize, $maxLines, $chunkSize);
        } finally {
            fclose($handle);
        }
    }

    private function resolveReadableFileSize(string $filePath): int
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return 0;
        }

        $fileSize = filesize($filePath);

        return $fileSize === false ? 0 : $fileSize;
    }

    /**
     * Core loop reading backward chunks in O(N) time and assembling completed log entry blocks.
     *
     * @param resource $handle Open file resource.
     * @param int $fileSize Total file size.
     * @param int $maxEntries Target count.
     * @param int $chunkSize Step chunk size.
     * @return array<int, string> Extracted entry blocks.
     */
    private function extractEntriesBackwards($handle, int $fileSize, int $maxEntries, int $chunkSize): array
    {
        $overlapLimit = strlen(self::ENTRY_DELIMITER) - 1;
        $overlap = '';
        /** @var list<string> $tailChunks */
        $tailChunks = [];
        /** @var array<int, string> $entries */
        $entries = [];
        $cursor = $fileSize;
        $scannedBytes = 0;

        while ($cursor > 0 && count($entries) < $maxEntries && $scannedBytes < self::MAX_BYTES_SCAN) {
            $readSize = min($chunkSize, $cursor);
            $cursor -= $readSize;
            $scannedBytes += $readSize;

            fseek($handle, $cursor, SEEK_SET);
            $searchBuf = (string) fread($handle, $readSize) . $overlap;

            if (!str_contains($searchBuf, self::ENTRY_DELIMITER)) {
                [$overlap, $remainder] = $this->splitBufferOverlap($searchBuf, $overlapLimit);
                $this->pushNonEmptyChunk($tailChunks, $remainder);
                continue;
            }

            $parts = explode(self::ENTRY_DELIMITER, $searchBuf);
            $firstPart = (string) array_shift($parts);
            $parts[count($parts) - 1] .= $this->joinTailChunks($tailChunks);
            $tailChunks = [];

            if ($this->appendReversedEntries($parts, $maxEntries, $entries)) {
                return $entries;
            }

            [$overlap, $remainder] = $this->splitBufferOverlap($firstPart, $overlapLimit);
            $this->pushNonEmptyChunk($tailChunks, $remainder);
        }

        $leftover = trim($overlap . $this->joinTailChunks($tailChunks));
        if (count($entries) < $maxEntries && $leftover !== '') {
            $entries[] = $leftover;
        }

        return $entries;
    }

    /**
     * @param list<string>       $parts
     * @param array<int, string> $entries
     */
    private function appendReversedEntries(array $parts, int $maxEntries, array &$entries): bool
    {
        foreach (array_reverse($parts) as $entryStr) {
            $trimmed = trim($entryStr);
            if ($trimmed === '') {
                continue;
            }
            $entries[] = $trimmed;
            if (count($entries) >= $maxEntries) {
                return true;
            }
        }

        return false;
    }

    /**
     * Core loop reading backward chunks in O(N) time for raw line splitting.
     *
     * @param resource $handle Open file resource.
     * @param int $fileSize Total file size.
     * @param int $maxLines Target line count.
     * @param int $chunkSize Step chunk size.
     * @return array<int, string> Extracted lines.
     */
    private function extractLinesBackwards($handle, int $fileSize, int $maxLines, int $chunkSize): array
    {
        $cursor = $this->trimTrailingLineBreaks($handle, $fileSize);
        if ($cursor === 0) {
            return [];
        }

        $overlap = '';
        /** @var list<string> $tailChunks */
        $tailChunks = [];
        /** @var array<int, string> $lines */
        $lines = [];
        $scannedBytes = 0;

        while ($cursor > 0 && count($lines) < $maxLines && $scannedBytes < self::MAX_BYTES_SCAN) {
            $readSize = min($chunkSize, $cursor);
            $cursor -= $readSize;
            $scannedBytes += $readSize;

            fseek($handle, $cursor, SEEK_SET);
            $searchBuf = (string) fread($handle, $readSize) . $overlap;
            $deferredLf = $cursor > 0 && str_starts_with($searchBuf, "\n");
            $workBuf = $deferredLf ? substr($searchBuf, 1) : $searchBuf;

            if (strpbrk($workBuf, "\r\n") === false) {
                $overlap = $this->updateLineOverlap($workBuf, $deferredLf, $tailChunks);
                continue;
            }

            $splitLines = preg_split("/\r\n|\n|\r/", $workBuf) ?: [$workBuf];
            $firstPart = (string) array_shift($splitLines);
            $splitLines[count($splitLines) - 1] .= $this->joinTailChunks($tailChunks);
            $tailChunks = [];

            if ($this->appendReversedLines($splitLines, $maxLines, $lines)) {
                return $lines;
            }

            $overlap = $this->updateLineOverlap($firstPart, $deferredLf, $tailChunks);
        }

        $leftover = $overlap . $this->joinTailChunks($tailChunks);
        if (count($lines) < $maxLines && $leftover !== '') {
            $lines[] = $leftover;
        }

        return $lines;
    }

    /**
     * @param list<string>       $splitLines
     * @param array<int, string> $lines
     */
    private function appendReversedLines(array $splitLines, int $maxLines, array &$lines): bool
    {
        foreach (array_reverse($splitLines) as $line) {
            $lines[] = $line;
            if (count($lines) >= $maxLines) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $tailChunks
     */
    private function updateLineOverlap(string $buffer, bool $deferredLf, array &$tailChunks): string
    {
        [$head, $remainder] = $this->splitBufferOverlap($buffer, 1);
        $this->pushNonEmptyChunk($tailChunks, $remainder);

        return ($deferredLf ? "\n" : '') . $head;
    }

    /**
     * @param list<string> $tailChunks
     */
    private function pushNonEmptyChunk(array &$tailChunks, string $remainder): void
    {
        if ($remainder !== '') {
            $tailChunks[] = $remainder;
        }
    }

    /**
     * @param resource $handle
     */
    private function trimTrailingLineBreaks($handle, int $cursor): int
    {
        while ($cursor > 0) {
            fseek($handle, $cursor - 1, SEEK_SET);
            $char = fgetc($handle);
            if ($char !== "\n" && $char !== "\r") {
                break;
            }
            $cursor--;
        }

        return $cursor;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitBufferOverlap(string $buffer, int $overlapLimit): array
    {
        if ($overlapLimit <= 0 || strlen($buffer) <= $overlapLimit) {
            return [$buffer, ''];
        }

        return [substr($buffer, 0, $overlapLimit), substr($buffer, $overlapLimit)];
    }

    /**
     * @param list<string> $tailChunks
     */
    private function joinTailChunks(array $tailChunks): string
    {
        return $tailChunks === [] ? '' : implode('', array_reverse($tailChunks));
    }
}
