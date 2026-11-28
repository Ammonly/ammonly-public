<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Widget Metadata Value Object.
 *
 * Immutable value object representing a widget catalog item from p_core_widget_records.
 * Defines widget attributes, default dimensions, constraints, and renderer class.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class WidgetMetadata
{
    /**
     * WidgetMetadata constructor.
     *
     * @param int                  $id            Widget primary key.
     * @param string               $name          Machine-readable widget code name.
     * @param string               $label         Human-readable display title.
     * @param string               $category      Widget category ('table', 'diagnostics', etc.).
     * @param string|null          $handlerClass  PHP Renderer class for server rendering.
     * @param int                  $defaultW      Default width in Gridstack columns (1-12).
     * @param int                  $defaultH      Default height in Gridstack rows.
     * @param int                  $minW          Minimum allowed width.
     * @param int                  $maxW          Maximum allowed width.
     * @param int                  $minH          Minimum allowed height.
     * @param int                  $maxH          Maximum allowed height.
     * @param bool                 $isResizable   Whether the tile can be resized.
     * @param bool                 $isMovable     Whether the tile can be dragged/moved.
     * @param bool                 $isActive      Whether the widget is available in system.
     * @param bool                 $isSystem      Whether the widget is core system-protected.
     * @param string|null          $description   Optional functional description.
     * @param array<string, mixed> $defaultParams Default JSON configuration parameters.
     */
    public function __construct(
        public int     $id,
        public string  $name,
        public string  $label,
        public string  $category = 'table',
        public ?string $handlerClass = null,
        public int     $defaultW = 12,
        public int     $defaultH = 8,
        public int     $minW = 4,
        public int     $maxW = 12,
        public int     $minH = 4,
        public int     $maxH = 24,
        public bool    $isResizable = true,
        public bool    $isMovable = true,
        public bool    $isActive = true,
        public bool    $isSystem = false,
        public ?string $description = null,
        public array   $defaultParams = [],
    ) {
    }

    /**
     * Creates a WidgetMetadata instance from a raw database row array.
     *
     * @param array<string, mixed> $row Raw database row from p_core_widget_records.
     * @return self Hydrated WidgetMetadata value object.
     */
    public static function fromRow(array $row): self
    {
        $defaultParams = [];
        if (isset($row['default_params']) && is_string($row['default_params'])) {
            $decoded = json_decode($row['default_params'], true);
            $defaultParams = is_array($decoded) ? $decoded : [];
        } elseif (is_array($row['default_params'] ?? null)) {
            $defaultParams = $row['default_params'];
        }

        return new self(
            id:            (int)    $row['id'],
            name:          (string) $row['name'],
            label:         (string) $row['label'],
            category:      (string) ($row['category'] ?? 'table'),
            handlerClass:  isset($row['handler_class']) ? (string) $row['handler_class'] : null,
            defaultW:      (int)    ($row['default_w'] ?? 12),
            defaultH:      (int)    ($row['default_h'] ?? 8),
            minW:          (int)    ($row['min_w'] ?? 4),
            maxW:          (int)    ($row['max_w'] ?? 12),
            minH:          (int)    ($row['min_h'] ?? 4),
            maxH:          (int)    ($row['max_h'] ?? 24),
            isResizable:   (bool)   ($row['is_resizable'] ?? true),
            isMovable:     (bool)   ($row['is_movable'] ?? true),
            isActive:      (bool)   ($row['is_active'] ?? true),
            isSystem:      (bool)   ($row['is_system'] ?? false),
            description:   isset($row['description']) ? (string) $row['description'] : null,
            defaultParams: $defaultParams,
        );
    }
}
