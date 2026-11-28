<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;

/**
 * Contract for low-level database persistence and entity hydration of widget placements.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
interface WidgetPlacementPersistenceServiceInterface
{
    /**
     * Resolves metadata and merged parameters for a catalog widget placement.
     *
     * @param array<string, mixed> $data Input configuration data.
     * @param PermissionContext $context Security context.
     * @return array<string, mixed> Enriched catalog widget data.
     */
    public function resolveCatalogWidgetData(array $data, PermissionContext $context): array;

    /**
     * Prepares configuration array for custom (non-catalog) dynamic widgets.
     *
     * @param array<string, mixed> $data Input configuration.
     * @param ModuleMetadata $targetModule Target module metadata.
     * @param string $widgetType Widget type identifier.
     * @param PermissionContext $context Security context.
     * @return array<string, mixed> Enriched custom widget data.
     */
    public function resolveCustomWidgetData(
        array $data,
        ModuleMetadata $targetModule,
        string $widgetType,
        PermissionContext $context
    ): array;

    /**
     * Inserts a custom widget record into the persistence store.
     *
     * @param array<string, mixed> $def Widget definition map.
     * @param int $width Default grid width.
     * @param int $height Default grid height.
     * @param int $userId Owner and creator user ID.
     * @return int Inserted widget primary key ID.
     */
    public function insertCustomWidgetRecord(array $def, int $width, int $height, int $userId): int;

    /**
     * Inserts relation grid placement record linking widget to module dashboard.
     *
     * @param string $uniqueName Unique placement relation name.
     * @param int $moduleId Target module ID.
     * @param int $widgetId Widget entity ID.
     * @param array{pos_y: int, width: int, height: int} $placement Grid dimensions.
     * @param array<string, mixed> $def Widget definition map.
     * @param int $userId Owner user ID.
     * @return int Created relation ID.
     */
    public function insertRelationGridRecord(
        string $uniqueName,
        int $moduleId,
        int $widgetId,
        array $placement,
        array $def,
        int $userId,
        ?int $tabId = null
    ): int;

    /**
     * Finds existing relation or builds an in-memory fallback entity after insertion.
     *
     * @param ModuleMetadata $targetModule Target module metadata.
     * @param int $newRelationId Primary key ID of created relation.
     * @param int $newWidgetId Primary key ID of created widget.
     * @param string $uniqueName Machine name of placement.
     * @param array{pos_y: int, width: int, height: int} $placement Grid dimensions.
     * @param array<string, mixed> $def Widget definition map.
     * @param int|null $tabId Optional custom grid tab ID.
     * @return RelationGridMetadata Hydrated relation metadata entity.
     */
    public function findOrBuildCreatedRelation(
        ModuleMetadata $targetModule,
        int $newRelationId,
        int $newWidgetId,
        string $uniqueName,
        array $placement,
        array $def,
        ?int $tabId = null
    ): RelationGridMetadata;

    /**
     * Looks up active widget catalog metadata by unique machine name.
     */
    public function resolveWidgetMetadata(string $name): ?WidgetMetadata;

    /**
     * Resolves the next vertical Y position in Gridstack layout for module dashboard.
     */
    public function resolveNextGridstackY(int $moduleId): int;

    /**
     * Safely normalizes JSON or mixed parameter payloads into an associative array.
     *
     * @param mixed $params Raw parameters string or array.
     * @return array<string, mixed> Normalized parameters map.
     */
    public function parseParamsArray(mixed $params): array;
}
