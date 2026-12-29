<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Security\Sanitizer\SvgXmlSanitizerServiceInterface;
use App\Core\Security\Validation\FileValidatorService;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Modules\Workspace\Start\Comments\Domain\Exception\CommentAttachmentException;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentAttachment;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Infrastructure\Factory\CommentRepositoryFactory;
use App\Shared\Infrastructure\Filesystem\SafeFile;
use Exception;
use PDO;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Service handling secure attachment processing, magic-byte validation, and storage (OWASP ASVS 5 / NIST)
 * governed by `#8 settings_parameters` (`comments_max_file_size_mb`, `comments_allowed_extensions`).
 *
 * @package App\Modules\Workspace\Start\Comments\Application\Service
 */
final readonly class CommentAttachmentService implements CommentAttachmentServiceInterface
{
    private const string COMMENTS_REL_PREFIX = 'comments/';
    private const string STORAGE_SUFFIX = '/storage';
    private const string DEFAULT_MIME = 'application/octet-stream';

    private CommentFileValidatorService $fileValidator;
    private FileValidatorService $coreFileValidator;

    public function __construct(
        private CommentRepositoryInterface $repository,
        private ?string $storageBasePath = null,
        private ?string $tier = null,
        private ?SvgXmlSanitizerServiceInterface $svgSanitizer = null,
        private ?PDO $pdo = null,
        ?CommentFileValidatorService $fileValidator = null,
    ) {
        $this->coreFileValidator = new FileValidatorService($this->svgSanitizer);
        $this->fileValidator = $fileValidator ?? new CommentFileValidatorService($this->coreFileValidator);
    }

    /**
     * Validates file size, extension allowlist, and strict magic-byte MIME parity.
     *
     * @throws CommentAttachmentException If validation fails.
     */
    public function validateFile(string $fileName, int $fileSize, ?string $tmpPath = null): void
    {
        $prefix = $this->resolveSettingsPrefix();
        $maxFileSizeMb = RuntimeSettingResolver::getInt('comments_max_file_size_mb', $this->pdo, $prefix, 250);
        $allowedExtensions = RuntimeSettingResolver::getStringList('comments_allowed_extensions', $this->pdo, $prefix);
        $this->fileValidator->validate($fileName, $fileSize, $maxFileSizeMb, $allowedExtensions, $tmpPath);
    }

    /**
     * Validates a PSR-7 UploadedFileInterface using pre-read size bounds and bounded magic-byte checks.
     *
     * @throws CommentAttachmentException If validation fails.
     */
    public function validateUploadedFile(UploadedFileInterface $file, string $originalName): string
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw CommentAttachmentException::forStorageFailure('Uploaded file transfer failed.');
        }

        $prefix = $this->resolveSettingsPrefix();
        $maxFileSizeMb = RuntimeSettingResolver::getInt('comments_max_file_size_mb', $this->pdo, $prefix, 250);
        $allowedExtensions = RuntimeSettingResolver::getStringList('comments_allowed_extensions', $this->pdo, $prefix);
        $maxBytes = $maxFileSizeMb * 1048576;

        $stream = $file->getStream();
        $knownSize = $file->getSize() ?? $stream->getSize();
        if ($knownSize !== null && ($knownSize <= 0 || $knownSize > $maxBytes)) {
            throw CommentAttachmentException::forExceededSize($knownSize, $maxFileSizeMb);
        }

        $uri = $stream->getMetadata('uri');
        if (is_string($uri) && $uri !== '' && is_file($uri)) {
            $diskSize = (int) ($knownSize ?? filesize($uri));
            return $this->fileValidator->validate($originalName, $diskSize, $maxFileSizeMb, $allowedExtensions, $uri);
        }

        $bytes = $this->readBoundedStreamBytes($stream, $maxBytes, $maxFileSizeMb);

        return $this->fileValidator->validate(
            $originalName,
            (int) ($knownSize ?? strlen($bytes)),
            $maxFileSizeMb,
            $allowedExtensions,
            null,
            $bytes
        );
    }

    private function readBoundedStreamBytes(
        \Psr\Http\Message\StreamInterface $stream,
        int $maxBytes,
        int $maxFileSizeMb,
    ): string {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $buffer = '';
        $total = 0;
        while (!$stream->eof()) {
            $chunk = $stream->read(65536);
            if ($chunk === '') {
                break;
            }
            $total += strlen($chunk);
            if ($total > $maxBytes) {
                if ($stream->isSeekable()) {
                    $stream->rewind();
                }
                throw CommentAttachmentException::forExceededSize($total, $maxFileSizeMb);
            }
            $buffer .= $chunk;
        }
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $buffer;
    }

    private function resolveSettingsPrefix(): ?string
    {
        return $this->pdo !== null || $this->tier !== null
            ? (new TierPrefixResolver(pdo: $this->pdo))->resolveTier($this->tier)->prefix()
            : null;
    }

    /**
     * Stores an uploaded attachment file securely on disk (strictly requires verified PHP upload source).
     */
    public function storeAttachment(
        string $tmpPath,
        string $originalName,
        int $fileSize,
        int $commentId,
        int $userId
    ): CommentAttachment {
        $this->validateFile($originalName, $fileSize, $tmpPath);

        if (!is_uploaded_file($tmpPath)) {
            throw CommentAttachmentException::forStorageFailure('Refusing non-uploaded file source.');
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $paths = $this->prepareDestinationPath($commentId, $ext);

        if (!move_uploaded_file($tmpPath, $paths[0])) {
            throw CommentAttachmentException::forStorageFailure('Upload relocation failed.');
        }

        return $this->finalizeStoredFile($paths, $originalName, $fileSize, $ext, $commentId, $userId);
    }

    /**
     * Stores a validated PSR-7 UploadedFileInterface via `moveTo()` without arbitrary local file copy.
     */
    public function storeUploadedFile(
        UploadedFileInterface $file,
        string $originalName,
        int $commentId,
        int $userId
    ): CommentAttachment {
        $detectedMime = $this->validateUploadedFile($file, $originalName);
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $fileSize = (int) ($file->getSize() ?? $file->getStream()->getSize() ?? 0);
        $paths = $this->prepareDestinationPath($commentId, $ext);

        try {
            $file->moveTo($paths[0]);
        } catch (Exception $e) {
            throw CommentAttachmentException::forStorageFailure('Upload relocation failed: ' . $e->getMessage());
        }

        return $this->finalizeStoredFile($paths, $originalName, $fileSize, $ext, $commentId, $userId, $detectedMime);
    }

    /**
     * Removes a previously stored attachment file from disk (used during transaction rollback).
     */
    public function deleteStoredFile(string $relativePath): void
    {
        $absPath = $this->resolveAbsolutePath($relativePath);
        if ($absPath === null) {
            return;
        }
        try {
            SafeFile::remove($absPath);
        } catch (Exception $e) {
            error_log('[CommentAttachmentService] Failed to clean up stored attachment: ' . $e->getMessage());
        }
    }

    public function resolveAbsolutePath(string $relativePath): ?string
    {
        $base = $this->resolveStorageBase();
        $tier = (new TierPrefixResolver(pdo: $this->pdo))->resolveTier($this->tier);
        $normalizedBase = rtrim(str_replace('\\', '/', $base), '/');
        $isStorageRoot = str_ends_with($normalizedBase, self::STORAGE_SUFFIX);
        $appRoot = $isStorageRoot ? dirname($normalizedBase) : $normalizedBase;

        $resolver = new TierStoragePathResolver();
        $commentsRoot = $isStorageRoot
            ? $resolver->getCommentsAttachmentPath($appRoot, null, $tier)
            : $normalizedBase . '/comments/' . $tier->value;

        $stripped = str_starts_with($relativePath, self::COMMENTS_REL_PREFIX)
            ? substr($relativePath, strlen(self::COMMENTS_REL_PREFIX))
            : $relativePath;

        $resolved = SafeStoragePathResolver::resolve($commentsRoot, $stripped);
        if ($resolved !== null) {
            return $resolved;
        }

        $legacyTierRoot = $isStorageRoot
            ? $resolver->getTierStorageRoot($appRoot, $tier)
            : $resolver->getTierStorageRoot($normalizedBase, $tier);

        return SafeStoragePathResolver::resolve($legacyTierRoot, $relativePath);
    }

    public function resolveStorageBase(): string
    {
        if ($this->storageBasePath !== null && $this->storageBasePath !== '') {
            return rtrim($this->storageBasePath, '\\/');
        }

        return dirname(__DIR__, 7) . DIRECTORY_SEPARATOR . 'storage';
    }

    /**
     * Fail-closed target record metadata lookup delegating to SqlCommentTargetMetadataRepository.
     *
     * Always returns null when backing DB/repository is unavailable, table lacks `id`, or row is inactive.
     *
     * @return array<string, mixed>|null
     */
    public static function loadTargetRecordMetadata(
        string $module,
        int $recordId,
        mixed $db = null,
        ?string $tablePrefix = null,
        ?int $actorTierId = null
    ): ?array {
        $repo = CommentRepositoryFactory::createTargetMetadataRepository($db, $tablePrefix);
        if ($repo === null) {
            return null;
        }

        return $repo->findActiveRecordMetadata($module, $recordId, $tablePrefix, $actorTierId);
    }

    /** @return array{0: string, 1: string} */
    private function prepareDestinationPath(int $commentId, string $ext): array
    {
        $safeDiskName = bin2hex(random_bytes(16)) . '.' . $ext;
        $storageDir = $this->resolveCommentsDirectory($commentId);
        if (!is_dir($storageDir) && !mkdir($storageDir, 0755, true) && !is_dir($storageDir)) {
            throw CommentAttachmentException::forStorageFailure('Directory could not be created');
        }

        $destination = $storageDir . DIRECTORY_SEPARATOR . $safeDiskName;
        $relativePath = self::COMMENTS_REL_PREFIX . $commentId . '/' . $safeDiskName;

        return [$destination, $relativePath];
    }

    /** @param array{0: string, 1: string} $paths */
    private function finalizeStoredFile(
        array $paths,
        string $originalName,
        int $fileSize,
        string $ext,
        int $commentId,
        int $userId,
        ?string $detectedMime = null
    ): CommentAttachment {
        [$destination, $relativePath] = $paths;
        if ($ext === 'svg') {
            $this->sanitizeStoredSvgOrCleanup($destination);
        }

        $mime = ($detectedMime !== null && $detectedMime !== '')
            ? $detectedMime
            : $this->detectStoredFileMime($destination);

        $token = bin2hex(random_bytes(24));
        $attachment = new CommentAttachment(
            id:            0,
            commentId:     $commentId,
            fileName:      $this->sanitizeOriginalFileName($originalName),
            filePath:      $relativePath,
            fileSize:      $fileSize,
            fileExtension: $ext,
            mimeType:      $mime ?: self::DEFAULT_MIME,
            token:         $token,
            createdBy:     $userId,
            createdAt:     date('Y-m-d H:i:s')
        );

        try {
            $newId = $this->repository->saveAttachment($attachment);
        } catch (Exception $e) {
            $this->removeFileSafely($destination);
            throw $e;
        }

        return new CommentAttachment(
            id:            $newId,
            commentId:     $commentId,
            fileName:      $attachment->fileName,
            filePath:      $attachment->filePath,
            fileSize:      $attachment->fileSize,
            fileExtension: $attachment->fileExtension,
            mimeType:      $attachment->mimeType,
            token:         $attachment->token,
            createdBy:     $attachment->createdBy,
            createdAt:     $attachment->createdAt
        );
    }

    private function sanitizeStoredSvgOrCleanup(string $destination): void
    {
        try {
            $this->coreFileValidator->sanitizeSvgFile($destination);
        } catch (Exception $e) {
            $this->removeFileSafely($destination);
            throw CommentAttachmentException::forStorageFailure('SVG sanitization failed: ' . $e->getMessage());
        }
    }

    private function removeFileSafely(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        try {
            SafeFile::remove($path);
        } catch (Exception $e) {
            error_log('[CommentAttachmentService] Cleanup removal failed: ' . $e->getMessage());
        }
    }

    private function detectStoredFileMime(string $destination): string
    {
        $mime = $this->coreFileValidator->detectMimeFromFile($destination);

        return $mime !== '' ? $mime : self::DEFAULT_MIME;
    }

    private function resolveCommentsDirectory(int $commentId): string
    {
        $base = $this->resolveStorageBase();
        $tier = (new TierPrefixResolver(pdo: $this->pdo))->resolveTier($this->tier);
        $normalizedBase = rtrim(str_replace('\\', '/', $base), '/');
        if (str_ends_with($normalizedBase, self::STORAGE_SUFFIX)) {
            return (new TierStoragePathResolver())->getCommentsAttachmentPath(
                dirname($normalizedBase),
                $commentId,
                $tier
            );
        }

        return $normalizedBase . '/comments/' . $tier->value . '/' . $commentId;
    }

    private function sanitizeOriginalFileName(string $name): string
    {
        $clean = preg_replace('/[^\p{L}\p{N}\._\- ]/u', '_', basename($name));

        return $clean !== null && $clean !== '' ? $clean : 'attachment';
    }
}
