<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Comments\Domain\Repository\CommentTargetMetadataRepositoryInterface;
use App\Modules\Comments\Infrastructure\Factory\CommentRepositoryFactory;
use Exception;

/**
 * Centralized fail-closed Application service authorizing parent record access and batch mention rows
 * across all 4 tiers (including Helpdesk `company_id`, `shared_with`, `owner`, `co_owners`, `special_access`).
 *
 * Never synthesizes fake records when backing storage or PermissionGuard is unavailable.
 *
 * @package App\Modules\Comments\Application\Service
 */
final readonly class CommentTargetAccessService
{
    private const array MODULE_TITLE_COLUMNS = [
        'tickets'   => 'subject',
        'companies' => 'name',
        'projects'  => 'project_name',
    ];

    public function __construct(
        private ?CommentTargetMetadataRepositoryInterface $metadataRepository = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?UniversalCrudServiceInterface $crudService = null,
    ) {
    }

    /**
     * Builds an access service from a legacy connection object without leaking PDO into Presentation.
     */
    public static function fromConnection(
        mixed $connection,
        ?PermissionGuard $permissionGuard = null,
        ?UniversalCrudServiceInterface $crudService = null,
        ?string $tablePrefix = null
    ): self {
        return new self(
            metadataRepository: CommentRepositoryFactory::createTargetMetadataRepository($connection, $tablePrefix),
            permissionGuard:    $permissionGuard,
            crudService:        $crudService,
        );
    }

    /**
     * Verifies whether the actor can perform `$op` on `$module/$recordId` (fail closed).
     */
    public function canAccessParentRecord(
        ?PermissionContext $ctx,
        string $module,
        int $recordId,
        string $op = 'read',
        ?string $tablePrefix = null
    ): bool {
        if (
            $ctx === null
            || !$ctx->isAuthenticated()
            || $recordId <= 0
            || preg_match('/^[a-z0-9_]+$/', $module) !== 1
        ) {
            return false;
        }

        if ($this->crudService !== null) {
            return $this->canAccessViaCrudService($ctx, $module, $recordId, $op);
        }

        $recordData = (
            $this->permissionGuard !== null
            && $this->metadataRepository !== null
            && $this->permissionGuard->canView($ctx, 'detail', $module)
        )
            ? $this->metadataRepository->findActiveRecordMetadata($module, $recordId, $tablePrefix, $ctx->actorTierId)
            : null;

        return $recordData !== null
            && $this->permissionGuard !== null
            && $this->permissionGuard->canRecord($ctx, $recordData + ['module_name' => $module], $op);
    }

    /**
     * Batch-authorizes comment rows grouped by target module (1 query per module, zero N+1) and
     * returns both the authorized rows and loaded metadata keyed by module and ID.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{
     *     rows: array<int, array<string, mixed>>,
     *     metadata: array<string, array<int, array<string, mixed>>>
     * }
     */
    public function filterAccessibleRowsWithMetadata(
        array $rows,
        ?PermissionContext $ctx,
        ?string $tablePrefix = null
    ): array {
        if (
            $rows === []
            || $ctx === null
            || !$ctx->isAuthenticated()
            || $this->permissionGuard === null
            || $this->metadataRepository === null
        ) {
            return ['rows' => [], 'metadata' => []];
        }

        $groupedIds = $this->groupValidTargetIdsByModule($rows, $ctx);
        $loadedByModule = $this->loadBatchedModuleMetadata($groupedIds, $ctx, $tablePrefix);
        $decisionCache = [];
        $authorized = [];

        foreach ($rows as $row) {
            $module = trim((string) ($row['target_module'] ?? ''));
            $recordId = (int) ($row['target_record_id'] ?? 0);
            if ($module === '' || $recordId <= 0) {
                continue;
            }
            $cacheKey = $module . ':' . $recordId;
            if (!array_key_exists($cacheKey, $decisionCache)) {
                $meta = $loadedByModule[$module][$recordId] ?? null;
                $decisionCache[$cacheKey] = $meta !== null
                    && $this->permissionGuard->canRecord($ctx, $meta + ['module_name' => $module], 'read');
            }
            if ($decisionCache[$cacheKey]) {
                $authorized[] = $row;
            }
        }

        return ['rows' => $authorized, 'metadata' => $loadedByModule];
    }

    /**
     * Resolves display name for the comment author from target metadata repository.
     */
    public function resolveAuthorDisplayName(PermissionContext $ctx): string
    {
        if ($this->metadataRepository === null || $ctx->getAuditActorUserId() <= 0) {
            return '';
        }

        return $this->metadataRepository->findAuthorDisplayName($ctx->getAuditActorUserId(), $ctx->actorTierId);
    }

    private function canAccessViaCrudService(
        PermissionContext $ctx,
        string $module,
        int $recordId,
        string $op
    ): bool {
        if ($this->crudService instanceof UniversalCrudService) {
            return $this->crudService->canAccessRecord($module, $recordId, $ctx, $op);
        }

        $allowed = false;
        try {
            $record = $this->crudService !== null ? $this->crudService->read($module, $recordId, $ctx) : [];
            if ($record !== []) {
                $allowed = $op === 'read'
                    || (
                        $this->permissionGuard !== null
                        && $this->permissionGuard->canRecord($ctx, $record + ['module_name' => $module], $op)
                    );
            }
        } catch (Exception $e) {
            error_log('[CommentTargetAccessService] Parent record access check denied: ' . $e->getMessage());
        }

        return $allowed;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, list<int>>
     */
    private function groupValidTargetIdsByModule(array $rows, PermissionContext $ctx): array
    {
        $grouped = [];
        $moduleAllowed = [];
        foreach ($rows as $row) {
            $module = trim((string) ($row['target_module'] ?? ''));
            $recordId = (int) ($row['target_record_id'] ?? 0);
            if ($recordId <= 0 || preg_match('/^[a-z0-9_]+$/', $module) !== 1) {
                continue;
            }
            if (!array_key_exists($module, $moduleAllowed)) {
                $moduleAllowed[$module] = $this->permissionGuard !== null
                    && $this->permissionGuard->canView($ctx, 'detail', $module);
            }
            if ($moduleAllowed[$module]) {
                $grouped[$module][] = $recordId;
            }
        }

        return $grouped;
    }

    /**
     * @param array<string, list<int>> $groupedIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function loadBatchedModuleMetadata(
        array $groupedIds,
        PermissionContext $ctx,
        ?string $tablePrefix
    ): array {
        if ($this->metadataRepository === null) {
            return [];
        }
        $loaded = [];
        foreach ($groupedIds as $module => $ids) {
            $titleCol = self::MODULE_TITLE_COLUMNS[$module] ?? null;
            $loaded[$module] = $this->metadataRepository->findActiveRecordsMetadataBatch(
                $module,
                $ids,
                $tablePrefix,
                $titleCol,
                $ctx->actorTierId
            );
        }

        return $loaded;
    }
}
