<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for hierarchical Document Folders across `crm` (`c_`) and `helpdesk` (`h_`) tiers.
 */
interface DocumentFolderRepositoryInterface
{
    /**
     * Lists all active folders (`special_access = 1`) scoped by optional Helpdesk `company_id`.
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveFolders(?int $companyId = null): array;

    /**
     * Finds a single active folder record by primary key.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $folderId): ?array;

    /**
     * Counts visible documents grouped by `folder_id` (`0` represents unfiled documents).
     *
     * @return array<int, int> Map of `folder_id => count` (`0` = unfiled).
     */
    public function countDocumentsByFolder(?int $companyId = null, ?int $ownerOnlyUserId = null): array;

    /**
     * Inserts a new folder record and returns its generated primary key.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): int;

    /**
     * Updates an existing active folder record.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $folderId, array $data): bool;

    /**
     * Atomically soft-deletes a folder (`special_access = 3`), promotes child folders to `$newParentId`,
     * and detaches documents (`folder_id = NULL`) inside a `FOR UPDATE` transaction.
     */
    public function softDeleteAndDetach(int $folderId, ?int $newParentId): bool;

    /**
     * Assigns a validated list of document IDs to `$folderId` (`null` clears folder assignment).
     *
     * @param list<int> $documentIds
     */
    public function assignDocumentsToFolder(array $documentIds, ?int $folderId): int;

    /**
     * Loads full security/ownership columns for a single document record by primary key.
     *
     * @return array<string, mixed>|null
     */
    public function findDocumentSecurityRow(int $documentId): ?array;
}
