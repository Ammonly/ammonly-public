<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Documents\Application\DTO\AssignDocumentsFolderDto;
use App\Modules\Workspace\Desk\Documents\Application\DTO\DocumentFolderSaveDto;
use App\Modules\Workspace\Desk\Documents\Domain\Exception\DocumentNotFoundException;
use App\Modules\Workspace\Desk\Documents\Domain\Repository\DocumentFolderRepositoryInterface;

/**
 * Application service managing hierarchical Document Folders, DAG cycle prevention,
 * rolled-up branch document counts, Helpdesk `company_id` isolation, and BOLA checks.
 */
final readonly class DocumentFolderService
{
    private const string MODULE_DOCUMENTS = 'documents';
    private const string ERR_FOLDER_NOT_FOUND = 'Folder not found.';
    private const int MAX_TREE_DEPTH = 8;

    public function __construct(
        private DocumentFolderRepositoryInterface $repository,
        private PermissionGuard $guard,
        private ?UniversalCrudServiceInterface $crudService = null,
    ) {
    }

    /**
     * Builds the folder tree summary and nested/flat nodes with rolled-up counts for `$ctx`.
     *
     * @return array{
     *     total_documents: int,
     *     unfiled_documents: int,
     *     can_create: bool,
     *     folders: list<array<string, mixed>>
     * }
     */
    public function getFolderTree(PermissionContext $ctx): array
    {
        if (!$this->guard->canView($ctx, self::MODULE_DOCUMENTS)) {
            throw new PermissionDeniedException('Access denied to documents module.');
        }

        $scopedCompanyId = $this->resolveScopedCompanyId($ctx);
        $ownerOnlyUserId = ($ctx->ownerScopeEnabled && !PermissionGuard::hasSuperuserCapability($ctx))
            ? $ctx->actorUserId
            : null;
        $rawFolders = $this->repository->listActiveFolders($scopedCompanyId);
        $countsByFolder = $this->repository->countDocumentsByFolder($scopedCompanyId, $ownerOnlyUserId);

        $totalDocuments = array_sum($countsByFolder);
        $unfiledDocuments = $countsByFolder[0] ?? 0;

        $canEditModule = $this->guard->canAction($ctx, 'edit', self::MODULE_DOCUMENTS);
        $canDeleteModule = $this->guard->canAction($ctx, 'delete', self::MODULE_DOCUMENTS);

        $nodesById = [];
        $childrenMap = [];
        foreach ($rawFolders as $row) {
            $recordWithMod = $row + ['module_name' => self::MODULE_DOCUMENTS];
            if (!$this->guard->canRecord($ctx, $recordWithMod, 'read')) {
                continue;
            }
            $id = (int) $row['id'];
            $parentId = isset($row['parent_id']) && (int) $row['parent_id'] > 0 ? (int) $row['parent_id'] : null;
            $nodesById[$id] = [
                'id'           => $id,
                'folder_name'  => (string) $row['folder_name'],
                'parent_id'    => $parentId,
                'color'        => (string) ($row['color'] ?? 'blue'),
                'icon_class'   => (string) ($row['icon_class'] ?? 'bi bi-folder2'),
                'sort_order'   => (int) ($row['sort_order'] ?? 10),
                'direct_count' => $countsByFolder[$id] ?? 0,
                'can_edit'     => $canEditModule && $this->guard->canRecord($ctx, $recordWithMod, 'edit'),
                'can_delete'   => $canDeleteModule && $this->guard->canRecord($ctx, $recordWithMod, 'delete'),
            ];
        }

        foreach ($nodesById as $id => &$node) {
            $pid = $node['parent_id'];
            if ($pid !== null && !isset($nodesById[$pid])) {
                $node['parent_id'] = null;
                $pid = null;
            }
            $childrenMap[$pid ?? 0][] = $id;
        }
        unset($node);

        $visited = [];
        $tree = $this->buildBranch(0, 0, $nodesById, $childrenMap, $visited);

        return [
            'total_documents'   => $totalDocuments,
            'unfiled_documents' => $unfiledDocuments,
            'can_create'        => $this->guard->canAction($ctx, 'create', self::MODULE_DOCUMENTS),
            'folders'           => $tree,
        ];
    }

    /**
     * Creates a new Document Folder after validating parent hierarchy and tenant isolation.
     *
     * @return array<string, mixed>
     */
    public function createFolder(DocumentFolderSaveDto $dto, PermissionContext $ctx): array
    {
        if (!$this->guard->canAction($ctx, 'create', self::MODULE_DOCUMENTS)) {
            throw new PermissionDeniedException('Access denied to create document folders.');
        }

        $scopedCompanyId = $this->resolveScopedCompanyId($ctx);
        $parentId = $this->validateParentFolder($dto->parentId, null, $scopedCompanyId, $ctx);
        $actorId = max(1, $ctx->actorUserId);

        $newId = $this->repository->create([
            'folder_name' => trim($dto->folderName),
            'parent_id'   => $parentId,
            'color'       => $dto->color,
            'icon_class'  => $dto->iconClass,
            'sort_order'  => $dto->sortOrder,
            'company_id'  => $scopedCompanyId,
            'created_by'  => $actorId,
            'owner'       => $actorId,
        ]);

        return $this->repository->findById($newId) ?? ['id' => $newId, 'folder_name' => trim($dto->folderName)];
    }

    /**
     * Updates an existing Document Folder enforcing BOLA, `company_id` isolation, and DAG acyclicity.
     *
     * @return array<string, mixed>
     */
    public function updateFolder(int $folderId, DocumentFolderSaveDto $dto, PermissionContext $ctx): array
    {
        if (!$this->guard->canAction($ctx, 'edit', self::MODULE_DOCUMENTS)) {
            throw new PermissionDeniedException('Access denied to edit document folders.');
        }

        $scopedCompanyId = $this->resolveScopedCompanyId($ctx);
        $existing = $this->requireAccessibleFolder($folderId, $ctx, 'edit', $scopedCompanyId);
        $parentId = $this->validateParentFolder($dto->parentId, (int) $existing['id'], $scopedCompanyId, $ctx);

        $this->repository->update($folderId, [
            'folder_name' => trim($dto->folderName),
            'parent_id'   => $parentId,
            'color'       => $dto->color,
            'icon_class'  => $dto->iconClass,
            'sort_order'  => $dto->sortOrder,
        ]);

        return $this->repository->findById($folderId) ?? $existing;
    }

    /**
     * Soft-deletes a folder and detaches its documents/subfolders atomically.
     */
    public function deleteFolder(int $folderId, PermissionContext $ctx): void
    {
        if (!$this->guard->canAction($ctx, 'delete', self::MODULE_DOCUMENTS)) {
            throw new PermissionDeniedException('Access denied to delete document folders.');
        }

        $scopedCompanyId = $this->resolveScopedCompanyId($ctx);
        $existing = $this->requireAccessibleFolder($folderId, $ctx, 'delete', $scopedCompanyId);
        $parentId = isset($existing['parent_id']) && (int) $existing['parent_id'] > 0
            ? (int) $existing['parent_id']
            : null;

        if (!$this->repository->softDeleteAndDetach($folderId, $parentId)) {
            throw new DocumentNotFoundException(self::ERR_FOLDER_NOT_FOUND);
        }
    }

    /**
     * Assigns authorized documents to `$dto->folderId` (or unfiles when `null`).
     */
    public function assignDocuments(AssignDocumentsFolderDto $dto, PermissionContext $ctx): int
    {
        if (!$this->guard->canAction($ctx, 'edit', self::MODULE_DOCUMENTS)) {
            throw new PermissionDeniedException('Access denied to edit documents.');
        }

        $scopedCompanyId = $this->resolveScopedCompanyId($ctx);
        if ($dto->folderId !== null) {
            $this->requireAccessibleFolder($dto->folderId, $ctx, 'read', $scopedCompanyId);
        }

        $cleanDocIds = [];
        foreach ($dto->documentIds as $rawDocId) {
            $docId = (int) $rawDocId;
            if ($docId <= 0) {
                continue;
            }
            $this->assertDocumentWriteAccess($docId, $ctx);
            $cleanDocIds[] = $docId;
        }

        return $this->repository->assignDocumentsToFolder($cleanDocIds, $dto->folderId);
    }

    private function assertDocumentWriteAccess(int $docId, PermissionContext $ctx): void
    {
        if ($this->crudService !== null) {
            try {
                $record = $this->crudService->read(self::MODULE_DOCUMENTS, $docId, $ctx);
            } catch (RecordNotFoundException) {
                throw new DocumentNotFoundException("Document #{$docId} not found.");
            }
        } else {
            $record = $this->repository->findDocumentSecurityRow($docId);
            if ($record === null || (int) ($record['special_access'] ?? 1) !== 1) {
                throw new DocumentNotFoundException("Document #{$docId} not found.");
            }
        }
        if (!$this->guard->canRecord($ctx, $record + ['module_name' => self::MODULE_DOCUMENTS], 'edit')) {
            throw new PermissionDeniedException('Access denied to document record.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requireAccessibleFolder(
        int $folderId,
        PermissionContext $ctx,
        string $operation,
        ?int $scopedCompanyId
    ): array {
        $folder = $this->repository->findById($folderId);
        if (!$this->isScopedFolderRow($folder, $scopedCompanyId) || $folder === null) {
            throw new DocumentNotFoundException(self::ERR_FOLDER_NOT_FOUND);
        }
        if (!$this->guard->canRecord($ctx, $folder + ['module_name' => self::MODULE_DOCUMENTS], $operation)) {
            throw new PermissionDeniedException('Access denied to folder record.');
        }

        return $folder;
    }

    /** @param array<string, mixed>|null $row */
    private function isScopedFolderRow(?array $row, ?int $scopedCompanyId): bool
    {
        if ($row === null) {
            return false;
        }

        return $scopedCompanyId === null
            ? true
            : (isset($row['company_id']) && (int) $row['company_id'] === $scopedCompanyId);
    }

    private function validateParentFolder(
        ?int $parentId,
        ?int $selfId,
        ?int $scopedCompanyId,
        ?PermissionContext $ctx = null,
    ): ?int {
        if ($parentId === null || $parentId <= 0) {
            return null;
        }
        if ($selfId !== null && $parentId === $selfId) {
            throw new ValidationException(['parent_id' => 'Folder cannot be its own parent.']);
        }

        $cursor = $parentId;
        $depth = 1;
        $seen = $selfId !== null ? [$selfId => true] : [];
        while ($cursor > 0) {
            $cursor = $this->resolveNextParentCursor($cursor, $depth, $seen, $scopedCompanyId, $ctx);
            ++$depth;
        }

        return $parentId;
    }

    /** @param array<int, bool> $seen */
    private function resolveNextParentCursor(
        int $cursor,
        int $depth,
        array &$seen,
        ?int $scopedCompanyId,
        ?PermissionContext $ctx,
    ): int {
        if (isset($seen[$cursor])) {
            throw new ValidationException(['parent_id' => 'Circular folder hierarchy is not allowed.']);
        }
        if ($depth >= self::MAX_TREE_DEPTH) {
            throw new ValidationException(['parent_id' => 'Maximum folder nesting depth exceeded.']);
        }
        $seen[$cursor] = true;
        $parentRow = $this->repository->findById($cursor);
        if (!$this->isScopedFolderRow($parentRow, $scopedCompanyId) || $parentRow === null) {
            throw new ValidationException(['parent_id' => 'Selected parent folder does not exist.']);
        }
        if (
            $ctx !== null
            && !$this->guard->canRecord($ctx, $parentRow + ['module_name' => self::MODULE_DOCUMENTS], 'read')
        ) {
            throw new PermissionDeniedException('Access denied to parent folder record.');
        }

        return isset($parentRow['parent_id']) ? (int) $parentRow['parent_id'] : 0;
    }

    private function resolveScopedCompanyId(PermissionContext $ctx): ?int
    {
        $tier = \App\Core\Tier\Domain\Model\AppTier::tryFromTierId($ctx->actorTierId);
        $hasCompanyIsolation = TierAccessPolicy::hasCompanyIsolationForContext($ctx);
        if (($tier === null || !$tier->hasCapability('workspace')) && !$hasCompanyIsolation) {
            throw new PermissionDeniedException(
                'Document folders are available exclusively in Workspace and company-isolated tiers.'
            );
        }
        if (!$hasCompanyIsolation) {
            return null;
        }
        if ($ctx->actorCompanyId !== null && $ctx->actorCompanyId > 0) {
            return $ctx->actorCompanyId;
        }
        if ($this->guard->canView($ctx, 'all_companies', self::MODULE_DOCUMENTS)) {
            return null;
        }

        throw new PermissionDeniedException('Company assignment is required in company-isolated tier.');
    }

    /**
     * @param array<int, array<string, mixed>> $nodesById
     * @param array<int, list<int>>            $childrenMap
     * @param array<int, bool>                 $visited
     * @return list<array<string, mixed>>
     */
    private function buildBranch(
        int $parentKey,
        int $depth,
        array $nodesById,
        array $childrenMap,
        array &$visited
    ): array {
        $result = [];
        foreach ($childrenMap[$parentKey] ?? [] as $childId) {
            if (isset($visited[$childId]) || !isset($nodesById[$childId])) {
                continue;
            }
            $visited[$childId] = true;
            $node = $nodesById[$childId];
            $children = $depth < self::MAX_TREE_DEPTH
                ? $this->buildBranch($childId, $depth + 1, $nodesById, $childrenMap, $visited)
                : [];

            $descendantIds = [$childId];
            $totalCount = (int) $node['direct_count'];
            foreach ($children as $sub) {
                $totalCount += (int) $sub['total_count'];
                foreach ($sub['descendant_ids'] as $dId) {
                    $descendantIds[] = (int) $dId;
                }
            }

            $node['depth'] = $depth;
            $node['total_count'] = $totalCount;
            $node['descendant_ids'] = array_values(array_unique($descendantIds));
            $node['children'] = $children;
            $result[] = $node;
        }

        return $result;
    }
}
