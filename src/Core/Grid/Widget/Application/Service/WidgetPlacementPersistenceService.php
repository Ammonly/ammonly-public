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
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;
use PDO;

/**
 * Service responsible for low-level database persistence and entity hydration for widget placements.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetPlacementPersistenceService implements WidgetPlacementPersistenceServiceInterface
{
    private const string TABLE_WIDGET_RECORDS = 'core_widget_records';
    private const string TABLE_RELATION_GRID = 'core_relation_grid_records';

    private string $tablePrefix;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private PDO                         $pdo,
        private ?PermissionGuard            $guard = null,
        ?string                             $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws PermissionDeniedException|DomainException
     */
    public function resolveCatalogWidgetData(array $data, PermissionContext $context): array
    {
        $this->assertAuthenticatedGuardAndTier($context);
        $catId = (int) ($data['catalog_widget_id'] ?? 0);
        $widgetTable = $this->quotedWidgetTable();
        $catStmt = $this->pdo->prepare("
            SELECT `id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`,
                   `description`, `default_params`
            FROM {$widgetTable}
            WHERE `id` = :id AND `is_active` = 1 AND `special_access` = 1
            LIMIT 1
        ");
        $catStmt->execute([':id' => $catId]);
        /** @var array<string, mixed>|false $catRow */
        $catRow = $catStmt->fetch(PDO::FETCH_ASSOC);
        if (!$catRow) {
            throw new DomainException("Catalog widget #{$catId} not found.", 404);
        }

        $uniqueWidgetName = (string) $catRow['name'];
        $label = trim((string) ($data['label'] ?? $data['title'] ?? ''));
        $label = $label !== '' ? $label : (string) $catRow['label'];

        $catParams = $this->parseParamsArray($catRow['default_params'] ?? null);
        $srcModName = trim((string) ($catParams['source_module'] ?? $catParams['module'] ?? ''));
        if ($srcModName !== '') {
            $this->assertSourceModuleViewable($srcModName, $context);
        }

        $widgetParams = is_array($data['widget_params'] ?? null) && !empty($data['widget_params'])
            ? $data['widget_params']
            : $catParams;
        $overrideModName = trim((string) (
            $widgetParams['source_module'] ?? $widgetParams['module']
            ?? $data['source_module'] ?? $data['module'] ?? ''
        ));
        if ($overrideModName !== '' && $overrideModName !== $srcModName) {
            $this->assertSourceModuleViewable($overrideModName, $context);
        }

        return [
            'widget_id'          => (int) $catRow['id'],
            'unique_widget_name' => $uniqueWidgetName,
            'label'              => $label,
            'category'           => (string) $catRow['category'],
            'handler_class'      => (string) $catRow['handler_class'],
            'description'        => (string) ($catRow['description'] ?? $uniqueWidgetName),
            'widget_params'      => $widgetParams,
            'params_json'        => (string) json_encode($widgetParams, JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws PermissionDeniedException|DomainException
     */
    public function resolveCustomWidgetData(
        array $data,
        ModuleMetadata $targetModule,
        string $widgetType,
        PermissionContext $context
    ): array {
        $this->assertAuthenticatedGuardAndTier($context);
        CrossTierBoundaryGuard::assertModuleTierBoundary($targetModule->name, $context);

        $widgetRecord = $this->resolveWidgetMetadata($widgetType);
        if ($widgetRecord === null) {
            throw new DomainException("Widget type '{$widgetType}' not found in catalog.", 404);
        }

        $sourceModuleName = trim((string) (
            $data['widget_params']['source_module'] ?? $data['widget_params']['module']
            ?? $data['source_module'] ?? $data['module'] ?? ''
        ));
        if ($sourceModuleName !== '') {
            $this->assertSourceModuleViewable($sourceModuleName, $context);
        }

        $label = trim((string) ($data['label'] ?? $data['title'] ?? 'New Widget'));
        $label = $label !== '' ? $label : $widgetRecord->label;
        $category = match ($widgetType) {
            'custom_list' => 'list',
            'custom_map'  => 'map',
            'custom_kpi'  => 'kpi',
            default       => 'chart',
        };
        $targetLabel = $targetModule->label !== '' ? $targetModule->label : $targetModule->name;
        $widgetParams = is_array($data['widget_params'] ?? null) ? $data['widget_params'] : [];

        return [
            'widget_id'          => null,
            'unique_widget_name' => 'wdg_' . $targetModule->name . '_' . time() . '_' . random_int(100, 999),
            'label'              => $label,
            'category'           => $category,
            'handler_class'      => $widgetRecord->handlerClass,
            'description'        => 'Custom ' . $category . ' widget for ' . $targetLabel,
            'widget_params'      => $widgetParams,
            'params_json'        => (string) json_encode($widgetParams, JSON_UNESCAPED_UNICODE),
        ];
    }

    /** @param array<string, mixed> $def */
    public function insertCustomWidgetRecord(array $def, int $width, int $height, int $userId): int
    {
        $widgetTable = $this->quotedWidgetTable();
        $widgetStmt = $this->pdo->prepare("
            INSERT INTO {$widgetTable}
                (`name`, `label`, `category`, `handler_class`,
                 `default_w`, `default_h`, `min_w`, `max_w`, `min_h`, `max_h`,
                 `is_resizable`, `is_movable`, `is_active`, `is_system`,
                 `description`, `default_params`, `special_access`, `created_by`, `owner`)
            VALUES
                (:name, :label, :category, :handler_class,
                 :default_w, :default_h, 3, 12, 3, 12,
                 1, 1, 1, 0,
                 :description, :default_params, 1, :created_by, :owner)
        ");
        $widgetStmt->execute([
            ':name'           => (string) $def['unique_widget_name'],
            ':label'          => (string) $def['label'],
            ':category'       => (string) $def['category'],
            ':handler_class'  => (string) $def['handler_class'],
            ':default_w'      => $width,
            ':default_h'      => $height,
            ':description'    => (string) $def['description'],
            ':default_params' => (string) $def['params_json'],
            ':created_by'     => $userId,
            ':owner'          => $userId,
        ]);

        $widgetId = (int) $this->pdo->lastInsertId();
        if ($widgetId === 0) {
            $checkStmt = $this->pdo->prepare("SELECT `id` FROM {$widgetTable} WHERE `name` = :name");
            $checkStmt->execute([':name' => (string) $def['unique_widget_name']]);
            $widgetId = (int) $checkStmt->fetchColumn();
        }

        return $widgetId;
    }

    /**
     * @param array{pos_y: int, width: int, height: int} $placement
     * @param array<string, mixed> $def
     */
    public function insertRelationGridRecord(
        string $uniqueName,
        int $moduleId,
        int $widgetId,
        array $placement,
        array $def,
        int $userId,
        ?int $tabId = null
    ): int {
        $relRawTable = $this->tablePrefix . self::TABLE_RELATION_GRID;
        $relTable = $this->quotedRelationTable();
        $hasTabCol = SqlTableSchemaHelper::hasColumn($this->pdo, $relRawTable, 'tab_id');
        $hasPrivCol = SqlTableSchemaHelper::hasColumn($this->pdo, $relRawTable, 'is_private');
        $hasSharedCol = SqlTableSchemaHelper::hasColumn($this->pdo, $relRawTable, 'is_shared');
        $effectiveTabId = ($hasTabCol && $tabId !== null && $tabId > 0) ? $tabId : null;
        $extraCols = ($hasTabCol ? ', `tab_id`' : '')
            . ($hasPrivCol ? ', `is_private`' : '')
            . ($hasSharedCol ? ', `is_shared`' : '');
        $extraVals = ($hasTabCol ? ', :tab_id' : '')
            . ($hasPrivCol ? ', 1' : '')
            . ($hasSharedCol ? ', 0' : '');
        $stmt = $this->pdo->prepare("
            INSERT INTO {$relTable}
                (`name`, `label`, `module_id`, `widget_id`,
                 `pos_x`, `pos_y`, `width`, `height`, `is_locked`, `widget_params`,
                 `is_active`, `sort_order`, `special_access`, `created_by`, `owner`{$extraCols})
            VALUES
                (:name, :label, :module_id, :widget_id,
                 :pos_x, :pos_y, :width, :height, 0, :widget_params,
                 1, 10, 1, :created_by, :owner{$extraVals})
        ");
        $params = [
            ':name'          => $uniqueName,
            ':label'         => (string) $def['label'],
            ':module_id'     => $moduleId,
            ':widget_id'     => $widgetId,
            ':pos_x'         => 0,
            ':pos_y'         => $placement['pos_y'],
            ':width'         => $placement['width'],
            ':height'        => $placement['height'],
            ':widget_params' => (string) $def['params_json'],
            ':created_by'    => $userId,
            ':owner'         => $userId,
        ];
        if ($hasTabCol) {
            $params[':tab_id'] = $effectiveTabId;
        }
        $stmt->execute($params);

        $newRelationId = (int) $this->pdo->lastInsertId();
        if ($newRelationId === 0) {
            $checkStmt = $this->pdo->prepare("SELECT `id` FROM {$relTable} WHERE `name` = :name");
            $checkStmt->execute([':name' => $uniqueName]);
            $newRelationId = (int) $checkStmt->fetchColumn();
        }
        $this->metadataRepository->clearCache();

        return $newRelationId;
    }

    /**
     * @param array{pos_y: int, width: int, height: int} $placement
     * @param array<string, mixed> $def
     */
    public function findOrBuildCreatedRelation(
        ModuleMetadata $targetModule,
        int $newRelationId,
        int $newWidgetId,
        string $uniqueName,
        array $placement,
        array $def,
        ?int $tabId = null
    ): RelationGridMetadata {
        $relations = $this->metadataRepository->findGridRelationsByModule($targetModule->id);
        $existingRelation = array_find(
            $relations,
            static fn(RelationGridMetadata $r): bool => $r->id === $newRelationId
        );
        if ($existingRelation !== null) {
            return $existingRelation;
        }

        /** @var array<string, mixed> $widgetParams */
        $widgetParams = $def['widget_params'];
        $createdWidget = new WidgetMetadata(
            id: $newWidgetId, name: (string) $def['unique_widget_name'], label: (string) $def['label'],
            category: (string) $def['category'], handlerClass: (string) $def['handler_class'],
            defaultW: $placement['width'], defaultH: $placement['height'], isResizable: true,
            isMovable: true, isActive: true, isSystem: false, description: (string) $def['description'],
            defaultParams: $widgetParams
        );

        return new RelationGridMetadata(
            id: $newRelationId, name: $uniqueName, label: (string) $def['label'],
            moduleId: $targetModule->id, widgetId: $newWidgetId, posX: 0, posY: $placement['pos_y'],
            width: $placement['width'], height: $placement['height'], isLocked: false,
            widgetParams: $widgetParams, isActive: true, sortOrder: 10, widget: $createdWidget,
            moduleName: $targetModule->name, tabId: ($tabId !== null && $tabId > 0) ? $tabId : null,
            owner: (int) ($def['owner'] ?? 0), createdBy: (int) ($def['owner'] ?? 0), isPrivate: true
        );
    }

    public function resolveWidgetMetadata(string $name): ?WidgetMetadata
    {
        return array_find(
            $this->metadataRepository->findAllActiveWidgets(),
            static fn(WidgetMetadata $w): bool => $w->name === $name
        );
    }

    public function resolveNextGridstackY(int $moduleId): int
    {
        $relTable = $this->quotedRelationTable();
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(`pos_y` + `height`), 0) AS `max_y` FROM {$relTable} WHERE `module_id` = :module_id"
        );
        $stmt->execute([':module_id' => $moduleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (int) ($row['max_y'] ?? 0);
    }

    private function assertAuthenticatedGuardAndTier(PermissionContext $context): PermissionGuard
    {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0 || $this->guard === null) {
            throw new PermissionDeniedException(
                'Authentication and permission guard are required for widget persistence.'
            );
        }

        $activeTier = AppTier::tryFromPrefix($this->tablePrefix);
        if (
            $activeTier !== null
            && $context->actorTierId !== AppTier::from('panel')->tierId()
            && $activeTier->tierId() !== $context->actorTierId
        ) {
            throw new PermissionDeniedException(
                sprintf('Cross-tier widget access to "%s" is forbidden.', $activeTier->value)
            );
        }

        return $this->guard;
    }

    private function assertSourceModuleViewable(string $moduleName, PermissionContext $context): void
    {
        $guard = $this->assertAuthenticatedGuardAndTier($context);
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        if (!$guard->canView($context, $moduleName, $moduleName)) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $moduleName));
        }
    }

    /** @return array<string, mixed> */
    public function parseParamsArray(mixed $params): array
    {
        if (is_array($params)) {
            return $params;
        }

        if (is_string($params) && $params !== '') {
            $decoded = json_decode($params, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    private function quotedWidgetTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . self::TABLE_WIDGET_RECORDS);
    }

    private function quotedRelationTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . self::TABLE_RELATION_GRID);
    }
}
