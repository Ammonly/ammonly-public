<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Documents\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Sanitizer\GlobalInputSanitizer;
use App\Core\Security\Sanitizer\SvgXmlSanitizerServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Documents\Domain\Exception\DocumentNotFoundException;
use App\Modules\Documents\Domain\Exception\FileSizeExceededException;
use App\Modules\Documents\Domain\Exception\InvalidExtensionException;
use App\Modules\Documents\Domain\Model\DocumentFile;
use App\Modules\Documents\Domain\Repository\DocumentRepositoryInterface;
use App\Modules\Documents\Infrastructure\Repository\SqlDocumentRepository;
use Exception;
use PDO;

/**
 * Service orchestrating file validation, storage, and mass document generation.
 *
 * @package App\Modules\Documents\Application\Service
 */
final readonly class DocumentUploadService
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s';

    private DocumentRepositoryInterface $repository;
    private DocumentFileValidator $fileValidator;
    private DocumentDiskStorageManager $diskStorageManager;

    /**
     * DocumentUploadService constructor.
     *
     * @param DocumentRepositoryInterface|PDO      $source            Repository or database connection.
     * @param DocumentVersioningService            $versioningService Versioning domain service.
     * @param string|null                          $storagePath       Optional custom root storage path.
     * @param SvgXmlSanitizerServiceInterface|null $sanitizer         Optional SVG/XML sanitizer service.
     * @param string                               $settingsPrefix    Settings table prefix.
     * @param string                               $documentsPrefix   Documents table prefix.
     */
    public function __construct(
        DocumentRepositoryInterface|PDO $source,
        private DocumentVersioningService $versioningService,
        ?string $storagePath = null,
        ?SvgXmlSanitizerServiceInterface $sanitizer = null,
        ?string $settingsPrefix = null,
        ?string $documentsPrefix = null
    ) {
        $resSettings = $settingsPrefix ?? AppTier::PREFIX_PANEL;
        $resDocs = $documentsPrefix ?? (new TierPrefixResolver())->resolvePrefix('documents');
        $this->repository = ($source instanceof DocumentRepositoryInterface)
            ? $source
            : new SqlDocumentRepository($source, $resSettings, $resDocs);
        $this->fileValidator = new DocumentFileValidator($sanitizer);
        $this->diskStorageManager = new DocumentDiskStorageManager($storagePath);
    }

    /**
     * Retrieves current document configuration parameters from database.
     *
     * @return array{allowed_extensions: array<string>, allow_other: bool, max_size_mb: int}
     */
    public function getSettings(): array
    {
        return $this->repository->getSettings();
    }

    /**
     * Validates file size and extension against system configuration parameters.
     *
     * @param string $fileName Original uploaded file name.
     * @param int    $fileSize File size in bytes.
     * @throws FileSizeExceededException If file size exceeds maximum permitted MB.
     * @throws InvalidExtensionException If file extension is not allowed.
     */
    public function validateFile(string $fileName, int $fileSize): void
    {
        $this->fileValidator->validateFile($fileName, $fileSize, $this->getSettings());
    }

    /**
     * Attaches an uploaded file to an existing document.
     *
     * @param string   $tempPath   Temporary file location on disk.
     * @param string   $clientName Original client filename.
     * @param int      $fileSize   File size in bytes.
     * @param string   $mimeType   MIME content type.
     * @param int      $documentId Target document identifier.
     * @param int|null $versionId  Optional version milestone link.
     * @param int      $userId     Uploader user identifier.
     * @return DocumentFile Attached file domain entity.
     */
    public function attachFileToDocument(
        string $tempPath,
        string $clientName,
        int $fileSize,
        string $mimeType,
        int $documentId,
        ?int $versionId = null,
        int $userId = 1
    ): DocumentFile {
        $clientName = GlobalInputSanitizer::sanitizeFilename($clientName);
        $this->validateFile($clientName, $fileSize);
        $this->fileValidator->validateMagicBytesAndSanitize($tempPath, $clientName);
        $detectedMime = $this->fileValidator->detectMagicMime($tempPath);
        unset($mimeType);

        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        $effectiveSize = ($ext === 'svg' || $ext === 'xml') && file_exists($tempPath)
            ? (int) filesize($tempPath)
            : $fileSize;

        $doc = $this->repository->findDocumentById($documentId);
        if ($doc === null) {
            throw DocumentNotFoundException::forId($documentId);
        }

        $storageDir = $this->diskStorageManager->resolveStorageDir($documentId);
        $safeName = $this->diskStorageManager->generateUniqueFileName($clientName);
        $destination = $storageDir . DIRECTORY_SEPARATOR . $safeName;

        $this->diskStorageManager->copyOrMoveFile($tempPath, $destination);

        $relativePath = 'documents/' . $documentId . '/' . $safeName;

        $fileId = $this->repository->insertDocumentFile([
            'document_id'    => $documentId,
            'version_id'     => $versionId,
            'file_name'      => $clientName,
            'file_path'      => $relativePath,
            'file_size'      => $effectiveSize,
            'file_extension' => $ext,
            'mime_type'      => $detectedMime,
            'sort_order'     => 0,
            'created_by'     => $userId,
            'created_at'     => date(self::DATE_FORMAT),
        ]);

        return new DocumentFile(
            $fileId,
            $documentId,
            $versionId,
            $clientName,
            $relativePath,
            $effectiveSize,
            $ext,
            $detectedMime,
            0,
            $userId,
            date(self::DATE_FORMAT)
        );
    }

    /**
     * Automatically creates independent Document records from an array of uploaded files.
     *
     * @param array<array{
     *     tmp_name: string,
     *     name: string,
     *     size: int,
     *     type?: string
     * }>       $files     List of uploaded file descriptors.
     * @param int $userId    Creating user identifier.
     * @param int|null $companyId Optional related company ID.
     * @param int|null $projectId Optional related project ID.
     * @return array<array{document_id: int, file_id: int, name: string}> List of created records.
     */
    public function bulkCreateDocumentsFromFiles(
        array $files,
        int $userId = 1,
        ?int $companyId = null,
        ?int $projectId = null
    ): array {
        $created = [];

        foreach ($files as $f) {
            $tmpPath = (string) ($f['tmp_name'] ?? '');
            $rawName = (string) ($f['name'] ?? 'Document');
            $rawName = GlobalInputSanitizer::sanitizeFilename($rawName);
            $size = (int) ($f['size'] ?? 0);
            $mime = (string) ($f['type'] ?? 'application/octet-stream');

            if ($tmpPath === '' || !file_exists($tmpPath) || $size === 0) {
                continue;
            }

            $this->validateFile($rawName, $size);

            $ext = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
            $cleanName = pathinfo($rawName, PATHINFO_FILENAME);
            if (trim($cleanName) === '') {
                $cleanName = $rawName;
            }

            $now = date(self::DATE_FORMAT);
            $docId = $this->repository->insertDocument([
                'document_name' => $cleanName,
                'extension'     => $ext,
                'company_id'    => $companyId,
                'project_id'    => $projectId,
                'created_by'    => $userId,
                'owner'         => $userId,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);

            $attached = $this->attachFileToDocument(
                $tmpPath,
                $rawName,
                $size,
                $mime,
                $docId,
                null,
                $userId
            );

            $this->versioningService->createInitialVersion($docId, [
                'document_name'   => $cleanName,
                'document_type'   => 'file',
                'document_status' => 'draft',
                'extension'       => $ext,
                'current_version' => '1.0',
                'company_id'      => $companyId,
                'project_id'      => $projectId,
                'primary_file'    => $rawName,
            ], $userId);

            $created[] = [
                'document_id' => $docId,
                'file_id'     => $attached->id,
                'name'        => $cleanName,
            ];
        }

        return $created;
    }

    /**
     * Fetches all attached files for a given document.
     *
     * @param int $documentId Target document identifier.
     * @return array<DocumentFile> List of files ordered by sort_order and ID.
     */
    public function getAttachedFiles(int $documentId): array
    {
        $rows = $this->repository->findAttachedFiles($documentId);

        $results = [];
        foreach ($rows as $r) {
            $results[] = new DocumentFile(
                (int) $r['id'],
                (int) $r['document_id'],
                $r['version_id'] !== null ? (int) $r['version_id'] : null,
                (string) $r['file_name'],
                (string) $r['file_path'],
                (int) $r['file_size'],
                (string) $r['file_extension'],
                (string) $r['mime_type'],
                (int) $r['sort_order'],
                (int) $r['created_by'],
                (string) $r['created_at']
            );
        }

        return $results;
    }

    /**
     * Retrieves single document file by document and file ID.
     *
     * @param int $documentId Document identifier.
     * @param int $fileId     File record identifier.
     * @return DocumentFile|null Domain entity or null if not found.
     */
    public function getFile(int $documentId, int $fileId): ?DocumentFile
    {
        $r = $this->repository->findFile($documentId, $fileId);
        if ($r === null) {
            return null;
        }

        return new DocumentFile(
            (int) $r['id'],
            (int) $r['document_id'],
            $r['version_id'] !== null ? (int) $r['version_id'] : null,
            (string) $r['file_name'],
            (string) $r['file_path'],
            (int) $r['file_size'],
            (string) $r['file_extension'],
            (string) $r['mime_type'],
            (int) $r['sort_order'],
            (int) $r['created_by'],
            (string) $r['created_at']
        );
    }

    /**
     * Removes an attached file from disk and database record.
     *
     * @param int $documentId Target document ID.
     * @param int $fileId     File ID to delete.
     * @return bool True if successfully deleted.
     */
    public function deleteFile(int $documentId, int $fileId): bool
    {
        $file = $this->getFile($documentId, $fileId);
        if ($file === null) {
            return false;
        }

        $this->diskStorageManager->deleteFromDisk($file->filePath);

        return $this->repository->deleteFileRecord($fileId, $documentId);
    }

    /**
     * Resolves absolute base storage directory for documents.
     *
     * @return string Absolute directory path.
     */
    public function resolveStorageBase(): string
    {
        return $this->diskStorageManager->resolveStorageBase();
    }

    /**
     * Resolves an existing document file path safely within the storage sandbox.
     */
    public function resolveExistingFilePath(string $relativePath): ?string
    {
        return $this->diskStorageManager->resolveExistingFilePath($relativePath);
    }

    /** @return array<string, mixed>|null */
    public static function loadDocumentAccessMetadata(int $documentId, mixed $db = null): ?array
    {
        if ($documentId <= 0 || !$db instanceof PDO) {
            return null;
        }
        $prefix = (new TierPrefixResolver())->resolvePrefix('documents');
        $table = $prefix . 'mod_documents_records';
        $quotedTable = \App\Core\Database\Security\SqlIdentifierValidator::quote($table);
        $result = null;
        try {
            $accessSql = SqlTableSchemaHelper::hasColumn($db, $table, 'special_access')
                ? ' AND `special_access` = 1'
                : '';
            $cols = ['`id`'];
            foreach (['owner', 'co_owners', 'special_access'] as $col) {
                if (SqlTableSchemaHelper::hasColumn($db, $table, $col)) {
                    $cols[] = "`{$col}`";
                }
            }
            $sql = 'SELECT ' . implode(', ', $cols) . " FROM {$quotedTable} WHERE `id` = :id{$accessSql} LIMIT 1";
            $stmt = $db->prepare($sql);
            $stmt->execute([':id' => $documentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $result = is_array($row) ? $row : null;
        } catch (Exception $e) {
            error_log('[DocumentUploadService] Document metadata lookup failed: ' . $e->getMessage());
        }

        return $result;
    }
}
