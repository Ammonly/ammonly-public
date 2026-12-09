<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Application\Dto\CreateGridTabRequestDto;
use App\Core\Grid\Widget\Application\Dto\UpdateGridTabRequestDto;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use DomainException;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Manages user-customizable Grid and Dashboard tabs (`{prefix}core_grid_tab_records`)
 * and widget-to-tab assignments (`{prefix}core_relation_grid_records.tab_id`).
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class GridTabsManagementService
{
    private string $tablePrefix;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private PDO $pdo,
        private ?PermissionGuard $guard = null,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /** Returns a tier-scoped service instance resolved from the incoming HTTP request. */
    public function forRequest(
        ServerRequestInterface $request,
        PermissionContext $context,
        ?WidgetTierContextResolver $tierResolver = null,
    ): self {
        $resolver = $tierResolver ?? new WidgetTierContextResolver();
        $scope = $resolver->resolveScope($request, $context, $this->tablePrefix);
        if (!$scope->isCrossTier) {
            return $this;
        }
        $tierMeta = new SqlMetadataRepository($this->pdo, null, null, null, $scope->tablePrefix);

        return new self($tierMeta, $this->pdo, $this->guard, $scope->tablePrefix);
    }

    /**
     * @return array<string, mixed>
     * @throws PermissionDeniedException|DomainException
     */
    public function createTab(CreateGridTabRequestDto $dto, PermissionContext $context): array
    {
        $guard = $this->assertAuthenticatedWithGuard($context);
        CrossTierBoundaryGuard::assertModuleTierBoundary($dto->module, $context);
        $module = $this->metadataRepository->findModule($dto->module);
        if (!$guard->canView($context, $module->name, $module->name)) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $module->name));
        }

        $tabsTable = $this->tablePrefix . 'core_grid_tab_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $tabsTable, 'module_id')) {
            throw new DomainException('Grid tabs storage is not initialized.', 503);
        }

        $quoted = SqlIdentifierValidator::quote($tabsTable);
        $cleanLabel = trim(strip_tags($dto->label));
        if ($cleanLabel === '') {
            throw new DomainException('Tab label cannot be empty.', 422);
        }
        $slug = $this->buildUniqueSlug($cleanLabel);
        $icon = trim($dto->iconClass) !== '' ? trim($dto->iconClass) : 'bi bi-grid-1x2';

        $sortStmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(`sort_order`), 0) + 10 FROM {$quoted} WHERE `module_id` = :mid AND `owner` = :uid"
        );
        $sortStmt->execute([':mid' => $module->id, ':uid' => $context->actorUserId]);
        $nextSort = (int) $sortStmt->fetchColumn();

        $hasSharedCol = SqlTableSchemaHelper::hasColumn($this->pdo, $tabsTable, 'is_shared');
        $canShare = $dto->isShared && $guard->canAction($context, 'manage_system_filters', 'engine') ? 1 : 0;
        $sharedCol = $hasSharedCol ? ', `is_shared`' : '';
        $sharedVal = $hasSharedCol ? ', :is_shared' : '';

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$quoted} (`module_id`, `name`, `label`, `icon_class`, `is_default`, `sort_order`, "
            . "`special_access`, `created_by`, `owner`{$sharedCol}) "
            . "VALUES (:mid, :name, :label, :icon, 0, :sort_order, 1, :uid, :owner{$sharedVal})"
        );
        $params = [
            ':mid'        => $module->id,
            ':name'       => $slug,
            ':label'      => mb_substr($cleanLabel, 0, 128),
            ':icon'       => substr($icon, 0, 64),
            ':sort_order' => max(10, $nextSort),
            ':uid'        => $context->actorUserId,
            ':owner'      => $context->actorUserId,
        ];
        if ($hasSharedCol) {
            $params[':is_shared'] = $canShare;
        }
        $stmt->execute($params);
        $id = (int) $this->pdo->lastInsertId();

        return [
            'id'         => $id,
            'tab_slug'   => 'tab_' . $id,
            'module'     => $module->name,
            'label'      => mb_substr($cleanLabel, 0, 128),
            'icon_class' => substr($icon, 0, 64),
            'is_shared'  => (bool) $canShare,
            'sort_order' => max(10, $nextSort),
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws PermissionDeniedException|DomainException
     */
    public function updateTab(int $tabId, UpdateGridTabRequestDto $dto, PermissionContext $context): array
    {
        $this->assertAuthenticatedWithGuard($context);
        $row = $this->fetchAuthorizedTabRow($tabId, $context);
        $cleanLabel = trim(strip_tags($dto->label));
        if ($cleanLabel === '') {
            throw new DomainException('Tab label cannot be empty.', 422);
        }

        $icon = trim($dto->iconClass) !== '' ? trim($dto->iconClass) : (string) $row['icon_class'];
        $quoted = SqlIdentifierValidator::quote($this->tablePrefix . 'core_grid_tab_records');
        $stmt = $this->pdo->prepare(
            "UPDATE {$quoted} SET `label` = :label, `icon_class` = :icon WHERE `id` = :id"
        );
        $stmt->execute([
            ':label' => mb_substr($cleanLabel, 0, 128),
            ':icon'  => substr($icon, 0, 64),
            ':id'    => $tabId,
        ]);

        return [
            'id'         => $tabId,
            'tab_slug'   => 'tab_' . $tabId,
            'label'      => mb_substr($cleanLabel, 0, 128),
            'icon_class' => substr($icon, 0, 64),
        ];
    }

    /**
     * Deletes a custom tab and moves its widgets back to the default Primary (`tab_id = NULL`) tab.
     *
     * @throws PermissionDeniedException|DomainException
     */
    public function deleteTab(int $tabId, PermissionContext $context): void
    {
        $this->assertAuthenticatedWithGuard($context);
        $row = $this->fetchAuthorizedTabRow($tabId, $context);
        if (!empty($row['is_default'])) {
            throw new DomainException('The default primary tab cannot be deleted.', 422);
        }

        $relTable = $this->tablePrefix . 'core_relation_grid_records';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'tab_id')) {
            $quotedRel = SqlIdentifierValidator::quote($relTable);
            $this->pdo->prepare("UPDATE {$quotedRel} SET `tab_id` = NULL WHERE `tab_id` = :tid")
                ->execute([':tid' => $tabId]);
        }

        $quotedTabs = SqlIdentifierValidator::quote($this->tablePrefix . 'core_grid_tab_records');
        $this->pdo->prepare("DELETE FROM {$quotedTabs} WHERE `id` = :id")->execute([':id' => $tabId]);
        $this->metadataRepository->clearCache();
    }

    /**
     * Moves a widget placement tile to the target tab (`null`/`0` = Primary tab).
     *
     * @return array{relation_id: int, tab_id: int|null}
     * @throws PermissionDeniedException|DomainException
     */
    public function moveWidgetToTab(int $relationId, ?int $targetTabId, PermissionContext $context): array
    {
        $guard = $this->assertAuthenticatedWithGuard($context);
        $relTable = $this->tablePrefix . 'core_relation_grid_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'tab_id')) {
            throw new DomainException('Widget tab assignment column is unavailable.', 503);
        }

        $quotedRel = SqlIdentifierValidator::quote($relTable);
        $privCols = (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'is_private') ? ', `is_private`' : '')
            . (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'is_shared') ? ', `is_shared`' : '');
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `module_id`, `owner`, `created_by`{$privCols} FROM {$quotedRel} WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $relationId]);
        /** @var array<string, mixed>|false $relRow */
        $relRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$relRow) {
            throw new DomainException('Widget relation not found.', 404);
        }

        $module = $this->metadataRepository->findModuleById((int) $relRow['module_id']);
        CrossTierBoundaryGuard::assertModuleTierBoundary($module->name, $context);
        if (!$guard->canView($context, $module->name, $module->name)) {
            throw new PermissionDeniedException('Forbidden: You lack access to this module grid.');
        }
        $this->assertPlacementRowMovable($relRow, $module->name, $context, $guard);

        $normalizedTabId = ($targetTabId !== null && $targetTabId > 0) ? $targetTabId : null;
        if ($normalizedTabId !== null) {
            $tabRow = $this->fetchAuthorizedTabRow($normalizedTabId, $context, false);
            if ((int) $tabRow['module_id'] !== $module->id) {
                throw new DomainException('Target tab belongs to a different module.', 422);
            }
        }

        $this->pdo->prepare("UPDATE {$quotedRel} SET `tab_id` = :tid WHERE `id` = :id")
            ->execute([':tid' => $normalizedTabId, ':id' => $relationId]);
        $this->metadataRepository->clearCache();

        return ['relation_id' => $relationId, 'tab_id' => $normalizedTabId];
    }

    /** @param array<string, mixed> $relRow */
    private function assertPlacementRowMovable(
        array $relRow,
        string $moduleName,
        PermissionContext $context,
        PermissionGuard $guard,
    ): void {
        $ownerId = (int) ($relRow['owner'] ?? 0);
        $isOwner = $ownerId === $context->actorUserId;
        $isPrivate = empty($relRow['is_shared'])
            && (array_key_exists('is_private', $relRow) ? (bool) $relRow['is_private'] : $ownerId > 1);
        $relRow['module_name'] = $moduleName;
        if (($isPrivate && !$isOwner) || (!$isOwner && !$guard->canRecord($context, $relRow, 'edit'))) {
            throw new PermissionDeniedException('Forbidden: You lack permission to move this widget.');
        }
    }

    /**
     * @return array<string, mixed>
     * @throws PermissionDeniedException|DomainException
     */
    private function fetchAuthorizedTabRow(
        int $tabId,
        PermissionContext $context,
        bool $allowSharedRead = false,
    ): array {
        $guard = $this->assertAuthenticatedWithGuard($context);
        $tabsTable = $this->tablePrefix . 'core_grid_tab_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $tabsTable, 'module_id')) {
            throw new DomainException('Grid tab not found.', 404);
        }

        $quoted = SqlIdentifierValidator::quote($tabsTable);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `module_id`, `name`, `label`, `icon_class`, `is_default`, `owner`, `is_shared` "
            . "FROM {$quoted} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $tabId]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('Grid tab not found.', 404);
        }

        $module = $this->metadataRepository->findModuleById((int) $row['module_id']);
        CrossTierBoundaryGuard::assertModuleTierBoundary($module->name, $context);
        if (!$guard->canView($context, $module->name, $module->name)) {
            throw new PermissionDeniedException('Access denied to module grid tab.');
        }

        $isOwner = (int) $row['owner'] === $context->actorUserId;
        $isSharedReadable = $allowSharedRead && (!empty($row['is_shared']) || !empty($row['is_default']));
        $row['module_name'] = $module->name;
        if (!$isOwner && !$isSharedReadable && !$guard->canRecord($context, $row, 'edit')) {
            throw new PermissionDeniedException('Forbidden: You do not own this grid tab.');
        }

        return $row;
    }

    private function buildUniqueSlug(string $label): string
    {
        $ascii = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $label));
        $trimmed = trim($ascii, '_');
        $base = $trimmed !== '' ? substr($trimmed, 0, 44) : 'tab';

        return $base . '_' . bin2hex(random_bytes(4));
    }

    private function assertAuthenticatedWithGuard(PermissionContext $context): PermissionGuard
    {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0 || $this->guard === null) {
            throw new PermissionDeniedException('Authentication required to manage grid tabs.');
        }

        return $this->guard;
    }
}
