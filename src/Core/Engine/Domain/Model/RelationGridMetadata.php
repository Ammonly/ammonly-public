<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Relation Grid Metadata Value Object.
 *
 * Immutable value object representing a widget placement instance on a module GRID view
 * from p_core_relation_grid_records. Defines Gridstack coordinates, dimension, lock status,
 * runtime parameters, and optional linked WidgetMetadata.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class RelationGridMetadata
{
    /**
     * RelationGridMetadata constructor.
     *
     * @param int                  $id           Relation primary key.
     * @param string               $name         Unique machine name for placement.
     * @param string               $label        Human-readable widget tile title.
     * @param int                  $moduleId     FK to p_core_module_records.
     * @param int                  $widgetId     FK to p_core_widget_records.
     * @param int                  $posX         Gridstack column offset (0-11).
     * @param int                  $posY         Gridstack row index.
     * @param int                  $width        Gridstack column width (1-12).
     * @param int                  $height       Gridstack row span.
     * @param bool                 $isLocked     Whether the tile position is fixed.
     * @param array<string, mixed> $widgetParams Runtime dynamic parameters JSON.
     * @param bool                 $isActive     Whether relation is active.
     * @param int                  $sortOrder    Evaluation and rendering order.
     * @param WidgetMetadata|null  $widget       Optional joined widget definition.
     * @param string|null          $moduleName   Optional joined source module name.
     */
    /**
     * @param array<string, mixed> $widgetParams
     * @param list<string>         $sharedWith
     */
    public function __construct(
        public int             $id,
        public string          $name,
        public string          $label,
        public int             $moduleId,
        public int             $widgetId = 1,
        public int             $posX = 0,
        public int             $posY = 0,
        public int             $width = 12,
        public int             $height = 8,
        public bool            $isLocked = false,
        public array           $widgetParams = [],
        public bool            $isActive = true,
        public int             $sortOrder = 10,
        public ?WidgetMetadata $widget = null,
        public ?string         $moduleName = null,
        public ?int            $tabId = null,
        public int             $owner = 0,
        public int             $createdBy = 0,
        public bool            $isPrivate = false,
        public bool            $isShared = false,
        public array           $sharedWith = [],
        public int             $specialAccess = 1,
    ) {
    }

    /**
     * Creates a RelationGridMetadata instance from a raw database row array.
     *
     * @param array<string, mixed> $row    Raw database row from p_core_relation_grid_records.
     * @param WidgetMetadata|null  $widget Optional joined widget metadata.
     * @return self Hydrated RelationGridMetadata value object.
     */
    public static function fromRow(array $row, ?WidgetMetadata $widget = null): self
    {
        $params = self::decodeJsonAssoc($row['widget_params'] ?? null);
        $rawTabId = isset($row['tab_id']) ? (int) $row['tab_id'] : 0;
        $owner = isset($row['owner']) ? (int) $row['owner'] : 0;
        $hasExplicitPrivate = array_key_exists('is_private', $row);
        $isPrivate = $hasExplicitPrivate
            ? (bool) $row['is_private']
            : ($owner > 1 || ($owner === 1 && $widget !== null && !$widget->isSystem));

        return new self(
            id:            (int)    $row['id'],
            name:          (string) $row['name'],
            label:         (string) $row['label'],
            moduleId:      (int)    $row['module_id'],
            widgetId:      (int)    ($row['widget_id'] ?? 1),
            posX:          (int)    ($row['pos_x'] ?? 0),
            posY:          (int)    ($row['pos_y'] ?? 0),
            width:         (int)    ($row['width'] ?? 12),
            height:        (int)    ($row['height'] ?? 8),
            isLocked:      (bool)   ($row['is_locked'] ?? false),
            widgetParams:  $params,
            isActive:      (bool)   ($row['is_active'] ?? true),
            sortOrder:     (int)    ($row['sort_order'] ?? 10),
            widget:        $widget,
            moduleName:    isset($row['source_module_name']) ? (string) $row['source_module_name'] : null,
            tabId:         $rawTabId > 0 ? $rawTabId : null,
            owner:         $owner,
            createdBy:     isset($row['created_by']) ? (int) $row['created_by'] : 0,
            isPrivate:     $isPrivate,
            isShared:      (bool)   ($row['is_shared'] ?? false),
            sharedWith:    self::decodeStringTokens($row['shared_with'] ?? null),
            specialAccess: isset($row['special_access']) ? (int) $row['special_access'] : 1,
        );
    }

    /**
     * Evaluates declarative placement visibility (`is_private`, `is_shared`, `shared_with`, `owner`).
     *
     * @param list<int> $actorStructureIds
     */
    public function isVisibleToActor(int $actorUserId, array $actorStructureIds = []): bool
    {
        if ($this->specialAccess !== 1) {
            return false;
        }
        $isOwner = $actorUserId > 0 && $this->owner === $actorUserId;
        if ($this->isPrivate && !$this->isShared) {
            return $isOwner;
        }

        return !($this->isShared && $this->sharedWith !== [])
            || $isOwner
            || $this->matchesSharedToken($actorUserId, $actorStructureIds);
    }

    /**
     * Returns a new instance with updated widget parameters.
     *
     * @param array<string, mixed> $params Updated widget runtime parameters.
     * @return self New immutable instance.
     */
    public function withWidgetParams(array $params): self
    {
        return new self(
            id: $this->id, name: $this->name, label: $this->label, moduleId: $this->moduleId,
            widgetId: $this->widgetId, posX: $this->posX, posY: $this->posY, width: $this->width,
            height: $this->height, isLocked: $this->isLocked, widgetParams: $params, isActive: $this->isActive,
            sortOrder: $this->sortOrder, widget: $this->widget, moduleName: $this->moduleName, tabId: $this->tabId,
            owner: $this->owner, createdBy: $this->createdBy, isPrivate: $this->isPrivate,
            isShared: $this->isShared, sharedWith: $this->sharedWith, specialAccess: $this->specialAccess,
        );
    }

    /**
     * Returns a new instance with updated Gridstack coordinates and dimensions.
     */
    public function withPosition(int $x, int $y, int $w, int $h): self
    {
        return new self(
            id: $this->id, name: $this->name, label: $this->label, moduleId: $this->moduleId,
            widgetId: $this->widgetId, posX: $x, posY: $y, width: $w, height: $h, isLocked: $this->isLocked,
            widgetParams: $this->widgetParams, isActive: $this->isActive, sortOrder: $this->sortOrder,
            widget: $this->widget, moduleName: $this->moduleName, tabId: $this->tabId, owner: $this->owner,
            createdBy: $this->createdBy, isPrivate: $this->isPrivate, isShared: $this->isShared,
            sharedWith: $this->sharedWith, specialAccess: $this->specialAccess,
        );
    }

    /** @param list<int> $actorStructureIds */
    private function matchesSharedToken(int $actorUserId, array $actorStructureIds): bool
    {
        foreach ($this->sharedWith as $token) {
            if ($actorUserId > 0 && ($token === (string) $actorUserId || $token === 'user_' . $actorUserId)) {
                return true;
            }
            if (str_starts_with($token, 'struct_') && in_array((int) substr($token, 7), $actorStructureIds, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private static function decodeJsonAssoc(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @return list<string> */
    private static function decodeStringTokens(mixed $raw): array
    {
        $arr = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : $raw;
        if (!is_array($arr)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn(mixed $v): string => is_scalar($v) ? trim((string) $v) : '',
            $arr
        ), static fn(string $s): bool => $s !== ''));
    }
}
