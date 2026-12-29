<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Document Domain Repository Contract Interface.
 *
 * Decouples document persistence operations, settings queries and file record attachments.
 *
 * @package App\Modules\Workspace\Desk\Documents\Domain\Repository
 */
interface DocumentRepositoryInterface
{
    /**
     * Retrieves current document configuration parameters from database.
     *
     * @return array{allowed_extensions: list<string>, allow_other: bool, max_size_mb: int}
     */
    public function getSettings(): array;

    /**
     * Checks if document exists by ID and returns its metadata if found.
     *
     * @param int $id Document ID.
     * @return array<string, mixed>|null Document row or null.
     */
    public function findDocumentById(int $id): ?array;

    /**
     * Inserts a new document record.
     *
     * @param array<string, mixed> $data Document fields map.
     * @return int Created document record ID.
     */
    public function insertDocument(array $data): int;

    /**
     * Inserts uploaded document file record and returns generated file ID.
     *
     * @param array<string, mixed> $fileData File attributes map.
     * @return int Inserted file record ID.
     */
    public function insertDocumentFile(array $fileData): int;

    /**
     * Finds all attached files for a given document.
     *
     * @param int $documentId Document ID.
     * @return array<int, array<string, mixed>> List of file records.
     */
    public function findAttachedFiles(int $documentId): array;

    /**
     * Finds single file record by document ID and file ID.
     *
     * @param int $documentId Document ID.
     * @param int $fileId     File record ID.
     * @return array<string, mixed>|null File record or null if not found.
     */
    public function findFile(int $documentId, int $fileId): ?array;

    /**
     * Deletes document file record from database.
     *
     * @param int $fileId File record ID.
     * @return bool True on success.
     */
    public function deleteFileRecord(int $fileId, ?int $documentId = null): bool;
}
