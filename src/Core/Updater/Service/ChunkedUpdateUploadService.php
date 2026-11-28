<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Exception\UpdaterException;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use FilesystemIterator;
use finfo;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Yiisoft\Files\FileHelper;

/**
 * Streams single-file and multi-part chunked `.zip` uploads safely without loading full archives into PHP RAM.
 *
 * @phpstan-type ChunkAppendResult array{
 *     complete:bool, assembled_path:?string, upload_id:string, chunk_index:int, total_chunks:int, bytes_received:int
 * }
 */
final readonly class ChunkedUpdateUploadService
{
    public const int MAX_ARCHIVE_BYTES = 268_435_456;
    public const int MAX_CHUNK_BYTES = 16_777_216;
    public const int MAX_TOTAL_CHUNKS = 256;
    public const int CHUNK_SESSION_TTL_SECONDS = 1800;

    private const int STREAM_BUFFER_BYTES = 1_048_576;
    private const string CHUNK_DIR_PREFIX = 'chunk_upl_';
    private const string UPLOAD_ID_REGEX = '/\A[a-f0-9]{32}\z/';
    private const string ZIP_LOCAL_HEADER_MAGIC = "PK\x03\x04";
    private const string ZIP_EMPTY_ARCHIVE_MAGIC = "PK\x05\x06";
    private const string ERR_BAD_ZIP_MAGIC = 'Invalid ZIP magic bytes rejected.';
    private const string PART_PATH_FMT = '%s/part_%04d.bin';
    private const string REL_META_FILE = '/meta.json';
    private const array ALLOWED_ZIP_MIMES = [
        'application/zip', 'application/x-zip-compressed', 'application/octet-stream',
    ];

    public function __construct(private string $projectRoot)
    {
    }

    public function writeVerifiedSingleUpload(UploadedFileInterface $file): string
    {
        $clientName = strtolower((string) ($file->getClientFilename() ?? ''));
        if ($clientName !== '' && !str_ends_with($clientName, '.zip')) {
            throw new UpdaterException('Only .zip update archives are accepted.');
        }
        $reportedSize = $file->getSize();
        if ($reportedSize !== null && ($reportedSize < 22 || $reportedSize > self::MAX_ARCHIVE_BYTES)) {
            throw new UpdaterException('Update archive must be non-empty and <= 256 MB.');
        }

        $tempPath = $this->createTempPath('upload_upd_', '.zip');
        $written = $this->streamToPrivateFile($file->getStream(), $tempPath, self::MAX_ARCHIVE_BYTES, true);
        if ($written < 22) {
            @unlink($tempPath);
            throw new UpdaterException('Update archive must be non-empty and <= 256 MB.');
        }
        $this->assertAllowedZipMimeOrUnlink($tempPath);

        return $tempPath;
    }

    public function writeTempChunkStream(UploadedFileInterface $chunk, bool $magic): string
    {
        $tempPath = $this->createTempPath('chunk_part_', '.part');
        $written = $this->streamToPrivateFile($chunk->getStream(), $tempPath, self::MAX_CHUNK_BYTES, $magic);
        if ($written <= 0) {
            @unlink($tempPath);
            throw new UpdaterException('Uploaded archive chunk cannot be empty.');
        }

        return $tempPath;
    }

    /** @return ChunkAppendResult */
    public function appendChunk(
        string $uploadId,
        int $chunkIndex,
        int $totalChunks,
        string $clientFilename,
        int $actorId,
        UploadedFileInterface $chunkFile,
    ): array {
        $tempChunk = $this->writeTempChunkStream($chunkFile, $chunkIndex === 0);
        try {
            return $this->appendChunkFromFile(
                $uploadId,
                $chunkIndex,
                $totalChunks,
                $clientFilename,
                $actorId,
                $tempChunk
            );
        } finally {
            if (is_file($tempChunk)) {
                @unlink($tempChunk);
            }
        }
    }

    /** @return ChunkAppendResult */
    public function appendChunkFromFile(
        string $uploadId,
        int $chunkIndex,
        int $totalChunks,
        string $clientFilename,
        int $actorId,
        string $chunkSourcePath,
    ): array {
        $this->pruneExpiredSessions();
        $cleanId = strtolower(trim($uploadId));
        $this->assertValidChunkRequest($cleanId, $chunkIndex, $totalChunks, $clientFilename, $actorId);
        $this->assertValidChunkSourceFile($chunkSourcePath, $chunkIndex === 0);

        $sessionDir = $this->resolveSessionDirectory($cleanId);
        $meta = $this->loadOrInitializeSessionMeta($sessionDir, $cleanId, $actorId, $totalChunks, $clientFilename);
        $partPath = sprintf(self::PART_PATH_FMT, $sessionDir, $chunkIndex);
        if (!@copy($chunkSourcePath, $partPath)) {
            throw new UpdaterException('Failed storing uploaded archive chunk.');
        }
        @chmod($partPath, 0600);

        $totalBytes = $this->calculateReceivedBytes($sessionDir, $totalChunks);
        if ($totalBytes > self::MAX_ARCHIVE_BYTES) {
            FileHelper::removeDirectory($sessionDir);
            throw new UpdaterException('Assembled update archive exceeds 256 MB maximum size.');
        }

        $meta['expires_at'] = time() + self::CHUNK_SESSION_TTL_SECONDS;
        file_put_contents($sessionDir . self::REL_META_FILE, (string) json_encode($meta, JSON_PRETTY_PRINT));
        @chmod($sessionDir . self::REL_META_FILE, 0600);

        $assembled = $this->areAllChunksPresent($sessionDir, $totalChunks)
            ? $this->assembleChunksAndCleanSession($sessionDir, $totalChunks)
            : null;

        return [
            'complete' => $assembled !== null, 'assembled_path' => $assembled, 'upload_id' => $cleanId,
            'chunk_index' => $chunkIndex, 'total_chunks' => $totalChunks, 'bytes_received' => $totalBytes,
        ];
    }

    private function assertValidChunkRequest(
        string $cleanId,
        int $chunkIndex,
        int $totalChunks,
        string $clientFilename,
        int $actorId,
    ): void {
        if ($actorId <= 0 || preg_match(self::UPLOAD_ID_REGEX, $cleanId) !== 1) {
            throw new UpdaterException('Invalid chunked upload session identifier.');
        }
        $badBounds = $totalChunks < 1 || $totalChunks > self::MAX_TOTAL_CHUNKS
            || $chunkIndex < 0 || $chunkIndex >= $totalChunks;
        if ($badBounds) {
            throw new UpdaterException('Chunk index or total chunk count is out of bounds.');
        }
        if (!str_ends_with(strtolower(trim($clientFilename)), '.zip')) {
            throw new UpdaterException('Only .zip update archives are accepted.');
        }
    }

    private function assertValidChunkSourceFile(string $chunkSourcePath, bool $isFirstChunk): void
    {
        if (is_link($chunkSourcePath) || !is_file($chunkSourcePath) || !is_readable($chunkSourcePath)) {
            throw new UpdaterException('Uploaded archive chunk file is unreadable.');
        }
        $chunkSize = (int) (@filesize($chunkSourcePath) ?: 0);
        if ($chunkSize <= 0 || $chunkSize > self::MAX_CHUNK_BYTES) {
            throw new UpdaterException('Uploaded archive chunk size is out of allowed bounds.');
        }
        $head = $isFirstChunk ? (string) file_get_contents($chunkSourcePath, false, null, 0, 4) : '';
        if ($isFirstChunk && !$this->hasZipMagicHeader($head)) {
            throw new UpdaterException(self::ERR_BAD_ZIP_MAGIC);
        }
    }

    public function pruneExpiredSessions(?int $now = null): int
    {
        $updatesDir = rtrim($this->projectRoot, '/\\') . '/storage/updates';
        if (is_link($updatesDir) || !is_dir($updatesDir)) {
            return 0;
        }
        $ts = $now ?? time();
        $pruned = 0;
        foreach (new FilesystemIterator($updatesDir, FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($this->isExpiredChunkSessionEntry($entry, $ts)) {
                FileHelper::removeDirectory($entry->getPathname());
                $pruned++;
            }
        }

        return $pruned;
    }

    private function isExpiredChunkSessionEntry(\SplFileInfo $entry, int $now): bool
    {
        if (!$entry->isDir() || $entry->isLink() || !str_starts_with($entry->getFilename(), self::CHUNK_DIR_PREFIX)) {
            return false;
        }
        $metaFile = $entry->getPathname() . self::REL_META_FILE;
        $raw = is_file($metaFile) ? (string) @file_get_contents($metaFile) : '';
        $meta = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;
        $exp = is_array($meta) ? (int) ($meta['expires_at'] ?? 0) : 0;

        return $exp <= 0 || $exp < $now;
    }

    private function streamToPrivateFile(StreamInterface $s, string $dest, int $max, bool $magic): int
    {
        if ($s->isSeekable()) {
            $s->rewind();
        }
        $fh = @fopen($dest, 'wb');
        if (!is_resource($fh)) {
            throw new UpdaterException('Unable to open temporary upload file for writing.');
        }
        @chmod($dest, 0600);
        try {
            $written = $this->copyStreamBounded($s, $fh, $max, $magic);
        } catch (UpdaterException $e) {
            fclose($fh);
            @unlink($dest);
            throw $e;
        }
        fclose($fh);

        return $written;
    }

    /** @param resource $fh */
    private function copyStreamBounded(StreamInterface $stream, mixed $fh, int $maxBytes, bool $magic): int
    {
        $written = 0;
        $headerChecked = !$magic;
        while (!$stream->eof()) {
            $chunk = $stream->read(self::STREAM_BUFFER_BYTES);
            if ($chunk === '') {
                break;
            }
            $this->assertChunkMagicOnce($chunk, $headerChecked);
            $written += strlen($chunk);
            if ($written > $maxBytes || fwrite($fh, $chunk) !== strlen($chunk)) {
                throw new UpdaterException('Uploaded payload exceeds byte limit or disk write failed.');
            }
        }
        if (!$headerChecked) {
            throw new UpdaterException(self::ERR_BAD_ZIP_MAGIC);
        }

        return $written;
    }

    private function assertChunkMagicOnce(string $chunk, bool &$headerChecked): void
    {
        if (!$headerChecked) {
            if (strlen($chunk) < 4 || !$this->hasZipMagicHeader(substr($chunk, 0, 4))) {
                throw new UpdaterException(self::ERR_BAD_ZIP_MAGIC);
            }
            $headerChecked = true;
        }
    }

    /** @return array<string, mixed> */
    private function loadOrInitializeSessionMeta(
        string $sessionDir,
        string $uploadId,
        int $actorId,
        int $totalChunks,
        string $clientFilename,
    ): array {
        $metaFile = $sessionDir . self::REL_META_FILE;
        if (is_dir($sessionDir) && is_file($metaFile)) {
            $raw = (string) @file_get_contents($metaFile);
            $meta = json_validate($raw) ? json_decode($raw, true) : null;
            if (!is_array($meta) || (int) ($meta['actor_id'] ?? 0) !== $actorId) {
                throw new UpdaterException('Access denied: upload session belongs to another administrator.');
            }
            if ((int) ($meta['total_chunks'] ?? 0) !== $totalChunks) {
                throw new UpdaterException('Total chunk count mismatch for active upload session.');
            }

            return $meta;
        }

        FileHelper::ensureDirectory($sessionDir, 0700);
        @chmod($sessionDir, 0700);
        $meta = [
            'upload_id' => $uploadId, 'actor_id' => $actorId, 'total_chunks' => $totalChunks,
            'filename' => basename(str_replace('\\', '/', $clientFilename)),
            'created_at' => time(), 'expires_at' => time() + self::CHUNK_SESSION_TTL_SECONDS,
        ];
        file_put_contents($metaFile, (string) json_encode($meta, JSON_PRETTY_PRINT));
        @chmod($metaFile, 0600);

        return $meta;
    }

    private function calculateReceivedBytes(string $sessionDir, int $totalChunks): int
    {
        $bytes = 0;
        for ($i = 0; $i < $totalChunks; $i++) {
            $part = sprintf(self::PART_PATH_FMT, $sessionDir, $i);
            if (is_file($part)) {
                $bytes += max(0, (int) (@filesize($part) ?: 0));
            }
        }

        return $bytes;
    }

    private function areAllChunksPresent(string $sessionDir, int $totalChunks): bool
    {
        for ($i = 0; $i < $totalChunks; $i++) {
            if (!is_file(sprintf(self::PART_PATH_FMT, $sessionDir, $i))) {
                return false;
            }
        }

        return true;
    }

    private function assembleChunksAndCleanSession(string $sessionDir, int $totalChunks): string
    {
        $assembledPath = $this->createTempPath('assembled_upd_', '.zip');
        $out = @fopen($assembledPath, 'wb');
        if (!is_resource($out)) {
            FileHelper::removeDirectory($sessionDir);
            throw new UpdaterException('Unable to create assembled update ZIP file.');
        }
        @chmod($assembledPath, 0600);

        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $in = @fopen(sprintf(self::PART_PATH_FMT, $sessionDir, $i), 'rb');
                if (!is_resource($in)) {
                    throw new UpdaterException(sprintf('Missing chunk #%d during ZIP assembly.', $i));
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
        } catch (UpdaterException $e) {
            fclose($out);
            @unlink($assembledPath);
            FileHelper::removeDirectory($sessionDir);
            throw $e;
        }
        fclose($out);
        FileHelper::removeDirectory($sessionDir);
        $this->assertAllowedZipMimeOrUnlink($assembledPath);

        return $assembledPath;
    }

    private function createTempPath(string $prefix, string $suffix): string
    {
        $tempDir = rtrim($this->projectRoot, '/\\') . '/storage/temp';
        SafeDirectory::ensure($tempDir, 0750);

        return $tempDir . '/' . $prefix . bin2hex(random_bytes(8)) . $suffix;
    }

    private function assertAllowedZipMimeOrUnlink(string $zipPath): void
    {
        $mime = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->file($zipPath));
        if (!in_array($mime, self::ALLOWED_ZIP_MIMES, true)) {
            @unlink($zipPath);
            throw new UpdaterException(sprintf('Disallowed archive MIME type "%s" rejected.', $mime));
        }
    }

    private function hasZipMagicHeader(string $fourBytes): bool
    {
        return $fourBytes === self::ZIP_LOCAL_HEADER_MAGIC || $fourBytes === self::ZIP_EMPTY_ARCHIVE_MAGIC;
    }

    private function resolveSessionDirectory(string $uploadId): string
    {
        return rtrim($this->projectRoot, '/\\') . '/storage/updates/' . self::CHUNK_DIR_PREFIX . $uploadId;
    }
}
