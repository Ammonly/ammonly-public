<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Application\Security\GridWidgetAccessGuard;
use App\Core\Grid\Widget\Domain\Repository\GridTabsRepositoryInterface;
use App\Core\Grid\Widget\Domain\Repository\WidgetPlacementRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlGridTabsRepository;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetPlacementRepository;
use App\Core\Grid\Widget\WidgetRegistryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use DomainException;
use Exception;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Manages grid widget placements: creation, hiding, restoration, and deletion with fail-closed CBAC.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetPlacementManagementService
{
    private const int DEFAULT_TILE_WIDTH = 4;
    private const int DEFAULT_TILE_HEIGHT = 4;
    private const string MSG_RELATION_NOT_FOUND = 'Widget relation not found.';
    private const string DEFAULT_MODULE = 'dashboard';

    private WidgetPlacementRepositoryInterface $placementRepository;
    private ?GridTabsRepositoryInterface $tabsRepository;
    private WidgetPlacementPersistenceServiceInterface $persistenceService;
    private HiddenWidgetQueryServiceInterface $hiddenWidgetQuery;
    private string $tablePrefix;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private WidgetRegistryInterface $widgetRegistry,
        PDO|WidgetPlacementRepositoryInterface $pdo,
        private ?PermissionGuard $guard = null,
        ?WidgetPlacementPersistenceServiceInterface $persistenceService = null,
        ?HiddenWidgetQueryServiceInterface $hiddenWidgetQuery = null,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->placementRepository = $pdo instanceof WidgetPlacementRepositoryInterface
            ? $pdo
            : new SqlWidgetPlacementRepository($pdo, $this->tablePrefix);
        $this->tabsRepository = $pdo instanceof PDO ? new SqlGridTabsRepository($pdo) : null;
        $this->persistenceService = $persistenceService ?? new WidgetPlacementPersistenceService(
            $this->metadataRepository,
            $this->placementRepository,
            $this->guard,
            $this->tablePrefix
        );
        $this->hiddenWidgetQuery = $hiddenWidgetQuery ?? new HiddenWidgetQueryService(
            $this->metadataRepository,
            $this->placementRepository,
            $this->tablePrefix,
            $this->guard
        );
    }

    /**
     * Creates and persists a new widget relation tile on the grid canvas.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws PermissionDeniedException|DomainException
     */
    public function createWidgetPlacement(
        array $data,
        PermissionContext $context,
        ServerRequestInterface $request,
    ): array {
        $guard = $this->assertAuthenticatedWithGuard($context);
        $accessGuard = new GridWidgetAccessGuard($guard);
        $targetModuleName = (string) ($data['target_module'] ?? self::DEFAULT_MODULE);
        CrossTierBoundaryGuard::assertModuleTierBoundary($targetModuleName, $context);
        $targetModule = $this->metadataRepository->findModule($targetModuleName);
        if (!$accessGuard->canCreatePlacementOnTarget($context, $targetModule, $data)) {
            throw new PermissionDeniedException(
                sprintf('Forbidden: You lack permission to create widgets in "%s".', $targetModule->name)
            );
        }

        $widgetType = (string) ($data['widget_type'] ?? 'custom_chart');
        $isCatalogWidget = ($widgetType === 'catalog_widget' || !empty($data['catalog_widget_id']));
        $def = $isCatalogWidget
            ? $this->persistenceService->resolveCatalogWidgetData($data, $context)
            : $this->persistenceService->resolveCustomWidgetData($data, $targetModule, $widgetType, $context);

        $width = max(3, min(12, (int) ($data['width'] ?? $data['tile_width'] ?? self::DEFAULT_TILE_WIDTH)));
        $height = max(3, min(12, (int) ($data['height'] ?? $data['tile_height'] ?? self::DEFAULT_TILE_HEIGHT)));
        $nextY = $this->persistenceService->resolveNextGridstackY($targetModule->id);
        $userId = $context->actorUserId;
        $newWidgetId = $isCatalogWidget
            ? (int) $def['widget_id']
            : $this->persistenceService->insertCustomWidgetRecord($def, $width, $height, $userId);

        $uniqueRelName = 'rel_' . $targetModule->name . '_' . time() . '_' . random_int(100, 999);
        $rawTabId = isset($data['tab_id']) ? (int) $data['tab_id'] : 0;
        $tabId = $rawTabId > 0 ? $rawTabId : null;
        if ($tabId !== null && $this->tabsRepository !== null) {
            $accessGuard->assertTargetTabWritable(
                $this->tabsRepository,
                $this->tablePrefix,
                $tabId,
                $targetModule,
                $context
            );
        }
        $def['owner'] = $userId;
        $placement = ['pos_y' => $nextY, 'width' => $width, 'height' => $height];
        $newRelationId = $this->persistenceService->insertRelationGridRecord(
            $uniqueRelName,
            $targetModule->id,
            $newWidgetId,
            $placement,
            $def,
            $userId,
            $tabId
        );
        $relation = $this->persistenceService->findOrBuildCreatedRelation(
            $targetModule,
            $newRelationId,
            $newWidgetId,
            $uniqueRelName,
            $placement,
            $def,
            $tabId
        );
        $html = $this->widgetRegistry->renderWidget($relation, $request, $context);

        return [
            'relation_id' => $newRelationId, 'tab_id' => $tabId, 'name' => $uniqueRelName,
            'label' => (string) $def['label'], 'pos_x' => 0, 'pos_y' => $nextY,
            'width' => $width, 'height' => $height, 'html' => $html, 'tile_html' => $html,
        ];
    }

    /**
     * Removes a widget relation tile from the grid.
     *
     * @throws PermissionDeniedException|DomainException
     */
    public function deleteWidgetPlacement(int $relationId, PermissionContext $context): void
    {
        $this->assertAuthenticatedWithGuard($context);
        $row = $this->fetchPlacementOwnershipRow($relationId);
        if (!$this->canManagePlacement($row, $context, 'delete')) {
            throw new PermissionDeniedException('Forbidden: You lack permission to delete this widget.');
        }

        $widgetId = (int) ($row['widget_id'] ?? 0);
        $this->placementRepository->deletePlacementAndCustomWidget($relationId, $widgetId);
        $this->metadataRepository->clearCache();
    }

    /**
     * Hides a widget relation tile from the grid by setting is_active = 0.
     *
     * @throws PermissionDeniedException|DomainException
     */
    public function hideWidgetPlacement(int $relationId, PermissionContext $context): void
    {
        $this->assertAuthenticatedWithGuard($context);
        $row = $this->fetchPlacementOwnershipRow($relationId);
        if (!$this->canManagePlacement($row, $context, 'edit')) {
            throw new PermissionDeniedException('Forbidden: You lack permission to hide this widget.');
        }

        $this->placementRepository->hidePlacement($relationId);
        $this->metadataRepository->clearCache();
    }

    /**
     * Retrieves list of hidden widgets for a given target module and user scope.
     *
     * @return list<array<string, mixed>>
     * @throws DomainException|PermissionDeniedException
     */
    public function getHiddenWidgets(string $moduleName, PermissionContext $context): array
    {
        return $this->hiddenWidgetQuery->getHiddenWidgets($moduleName, $context);
    }

    /**
     * Restores a previously hidden widget relation tile back onto the grid canvas.
     *
     * @return array<string, mixed>
     * @throws PermissionDeniedException|DomainException
     */
    public function restoreWidgetPlacement(
        int $relationId,
        PermissionContext $context,
        ServerRequestInterface $request,
    ): array {
        $this->assertAuthenticatedWithGuard($context);
        $row = $this->placementRepository->findRestorablePlacementRow($relationId);
        if ($row === null) {
            throw new DomainException(self::MSG_RELATION_NOT_FOUND, 404);
        }
        if (!$this->canManagePlacement($row, $context, 'edit')) {
            throw new PermissionDeniedException('Forbidden: You lack permission to restore this widget.');
        }

        $moduleId = (int) $row['module_id'];
        $nextY = $this->persistenceService->resolveNextGridstackY($moduleId);
        $this->placementRepository->activateRestoredPlacement($relationId, $nextY);
        $this->metadataRepository->clearCache();

        $restoredRelation = $this->resolveRestoredRelation($relationId, $moduleId, $nextY, $row);
        $html = $this->widgetRegistry->renderWidget($restoredRelation, $request, $context);

        return [
            'relation_id' => $relationId,
            'name' => (string) $row['name'],
            'label' => (string) $row['label'],
            'pos_x' => (int) $row['pos_x'],
            'pos_y' => $nextY,
            'width' => (int) $row['width'],
            'height' => (int) $row['height'],
            'tile_html' => $html,
        ];
    }

    /** @return array<string, mixed> */
    private function fetchPlacementOwnershipRow(int $relationId): array
    {
        $row = $this->placementRepository->findPlacementOwnershipRow($relationId);
        if ($row === null) {
            throw new DomainException(self::MSG_RELATION_NOT_FOUND, 404);
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function resolveRestoredRelation(
        int $relationId,
        int $moduleId,
        int $nextY,
        array $row,
    ): RelationGridMetadata {
        $relations = $this->metadataRepository->findGridRelationsByModule($moduleId);
        $existing = array_find($relations, static fn(RelationGridMetadata $r): bool => $r->id === $relationId);
        if ($existing !== null) {
            return $existing;
        }

        /** @var array<string, mixed> $widgetParams */
        $widgetParams = json_decode((string) ($row['widget_params'] ?? '{}'), true) ?? [];
        $targetModule = array_find(
            $this->metadataRepository->findAllActiveModules(),
            static fn($mod): bool => $mod->id === $moduleId
        );

        $widgetMeta = new WidgetMetadata(
            id: (int) $row['widget_id'],
            name: (string) $row['widget_name'],
            label: (string) $row['label'],
            category: (string) $row['category'],
            handlerClass: (string) ($row['handler_class'] ?? ''),
            defaultW: (int) $row['width'],
            defaultH: (int) $row['height'],
            description: (string) ($row['description'] ?? ''),
            defaultParams: $widgetParams
        );

        return new RelationGridMetadata(
            id: $relationId,
            name: (string) $row['name'],
            label: (string) $row['label'],
            moduleId: $moduleId,
            widgetId: (int) $row['widget_id'],
            posX: (int) $row['pos_x'],
            posY: $nextY,
            width: (int) $row['width'],
            height: (int) $row['height'],
            widgetParams: $widgetParams,
            widget: $widgetMeta,
            moduleName: $targetModule !== null ? $targetModule->name : self::DEFAULT_MODULE
        );
    }

    private function assertAuthenticatedWithGuard(PermissionContext $context): PermissionGuard
    {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0 || $this->guard === null) {
            throw new PermissionDeniedException(
                'Authentication and permission guard are required to manage widget placements.'
            );
        }

        return $this->guard;
    }

    /** @param array<string, mixed> $row */
    private function canManagePlacement(array $row, PermissionContext $context, string $operation): bool
    {
        if ($this->guard === null) {
            return false;
        }
        $targetMod = $this->resolvePlacementModule((int) ($row['module_id'] ?? 0));
        $effectiveModule = $targetMod !== null ? $targetMod->name : self::DEFAULT_MODULE;

        return (new GridWidgetAccessGuard($this->guard))->canManagePlacementRow(
            $row,
            $targetMod,
            $effectiveModule,
            $context,
            $operation
        );
    }

    private function resolvePlacementModule(int $moduleId): ?ModuleMetadata
    {
        if ($moduleId <= 0) {
            return null;
        }
        try {
            return $this->metadataRepository->findModuleById($moduleId);
        } catch (Exception) {
            return array_find(
                $this->metadataRepository->findAllActiveModules(),
                static fn($mod): bool => $mod->id === $moduleId
            );
        }
    }
}
