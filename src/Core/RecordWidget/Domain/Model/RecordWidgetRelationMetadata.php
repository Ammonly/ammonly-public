<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable value object representing a record widget placement from p_core_relation_record_widget_records.
 *
 * @package App\Core\RecordWidget\Domain\Model
 */
final readonly class RecordWidgetRelationMetadata
{
    /**
     * @param int                       $id           Primary key.
     * @param string                    $name         Placement unique name.
     * @param string                    $label        Placement title.
     * @param int                       $moduleId     Target module ID.
     * @param int                       $widgetId     Widget catalog ID.
     * @param int                       $posX         Column offset (0-11).
     * @param int                       $posY         Row offset.
     * @param int                       $width        Grid column span (1-12).
     * @param int                       $height       Grid row span.
     * @param bool                      $isLocked     Whether tile is locked.
     * @param array<string, mixed>      $widgetParams Runtime parameters.
     * @param int|null                  $userId       Optional user ID for personalized layouts.
     * @param bool                      $isActive     Active status flag.
     * @param int                       $sortOrder    Evaluation ordering.
     * @param RecordWidgetMetadata|null $widget       Embedded catalog metadata if joined.
     */
    public function __construct(
        public int                   $id,
        public string                $name,
        public string                $label,
        public int                   $moduleId,
        public int                   $widgetId,
        public int                   $posX,
        public int                   $posY,
        public int                   $width,
        public int                   $height,
        public bool                  $isLocked,
        public array                 $widgetParams,
        public ?int                  $userId,
        public bool                  $isActive,
        public int                   $sortOrder,
        public ?RecordWidgetMetadata $widget = null
    ) {
    }

    /**
     * Factory creating a RecordWidgetRelationMetadata from a raw database row.
     *
     * @param array<string, mixed>      $row    Database row.
     * @param RecordWidgetMetadata|null $widget Joined widget metadata.
     * @return self
     */
    public static function fromRow(array $row, ?RecordWidgetMetadata $widget = null): self
    {
        $widgetParams = [];
        if (isset($row['widget_params']) && is_string($row['widget_params'])) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($row['widget_params'], true) ?? [];
            $widgetParams = $decoded;
        } elseif (isset($row['widget_params']) && is_array($row['widget_params'])) {
            /** @var array<string, mixed> $widgetParams */
            $widgetParams = $row['widget_params'];
        }

        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['name'] ?? ''),
            (string) ($row['label'] ?? ''),
            (int) ($row['module_id'] ?? 0),
            (int) ($row['widget_id'] ?? 0),
            (int) ($row['pos_x'] ?? 0),
            (int) ($row['pos_y'] ?? 0),
            (int) ($row['width'] ?? 6),
            (int) ($row['height'] ?? 6),
            (bool) ($row['is_locked'] ?? 0),
            $widgetParams,
            isset($row['user_id']) ? (int) $row['user_id'] : null,
            (bool) ($row['is_active'] ?? 1),
            (int) ($row['sort_order'] ?? 10),
            $widget
        );
    }
}
