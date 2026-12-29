<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Documents\Domain\Model\DocumentVersion;

/**
 * Pure Domain persistence contract for Document lifecycle versioning, snapshots, and rollback.
 */
interface DocumentVersionRepositoryInterface
{
    /**
     * @param array<string, mixed>                                                      $snapshot
     * @param array{type?: string, tag?: ?string, summary?: ?string, is_current?: bool} $meta
     */
    public function insertVersion(
        int $documentId,
        string $versionNum,
        array $snapshot,
        int $userId,
        array $meta = [],
    ): DocumentVersion;

    /**
     * @param callable(string): string                                                  $nextVersionResolver
     * @param array{type?: string, tag?: ?string, summary?: ?string, is_current?: bool} $meta
     */
    public function createNextVersionTransactionally(
        int $documentId,
        int $userId,
        callable $nextVersionResolver,
        array $meta,
    ): DocumentVersion;

    /** @return array{snapshot: array<string, mixed>, version_number: string} */
    public function findVersionSnapshotOrFail(int $documentId, int $versionId): array;

    /**
     * @param array<string, mixed>                  $restoredFields
     * @param callable(): DocumentVersion           $createRollbackVersion
     */
    public function restoreDocumentFieldsAndRecordRollback(
        int $documentId,
        array $restoredFields,
        callable $createRollbackVersion,
    ): DocumentVersion;

    /** @return array<int, DocumentVersion> */
    public function findVersionHistory(int $documentId): array;
}
