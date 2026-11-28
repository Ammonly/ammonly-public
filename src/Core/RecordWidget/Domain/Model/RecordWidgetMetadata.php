<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable value object representing a record widget catalog item from p_core_record_widget_records.
 *
 * @package App\Core\RecordWidget\Domain\Model
 */
final readonly class RecordWidgetMetadata
{
    /**
     * @param int                  $id               Primary key.
     * @param string               $name             Unique machine name.
     * @param string               $label            Display label.
     * @param string               $category         Widget category (e.g. overview, activity, relations).
     * @param string               $widgetType       Widget classification (fields_card, timeline, kpi_metric, etc).
     * @param string|null          $handlerClass     PHP renderer class implementing RecordWidgetRendererInterface.
     * @param bool                 $isGlobal         Whether widget is available on all modules.
     * @param array<string>|null   $supportedModules List of module names where widget is permitted.
     * @param int                  $defaultW         Default width in Gridstack columns (1-12).
     * @param int                  $defaultH         Default height in Gridstack rows.
     * @param int                  $minW             Minimum column span.
     * @param int                  $maxW             Maximum column span.
     * @param int                  $minH             Minimum row span.
     * @param int                  $maxH             Maximum row span.
     * @param bool                 $isResizable      Whether tile size can be modified.
     * @param bool                 $isMovable        Whether tile position can be dragged.
     * @param bool                 $isActive         Active status flag.
     * @param bool                 $isSystem         System-protected status flag.
     * @param string|null          $description      Human-readable description.
     * @param array<string, mixed> $defaultParams    Default widget configuration parameters.
     */
    public function __construct(
        public int     $id,
        public string  $name,
        public string  $label,
        public string  $category,
        public string  $widgetType,
        public ?string $handlerClass,
        public bool    $isGlobal,
        public ?array  $supportedModules,
        public int     $defaultW,
        public int     $defaultH,
        public int     $minW,
        public int     $maxW,
        public int     $minH,
        public int     $maxH,
        public bool    $isResizable,
        public bool    $isMovable,
        public bool    $isActive,
        public bool    $isSystem,
        public ?string $description,
        public array   $defaultParams
    ) {
    }

    /**
     * Factory creating a RecordWidgetMetadata instance from a raw database row.
     *
     * @param array<string, mixed> $row Database row from p_core_record_widget_records.
     * @return self
     */
    public static function fromRow(array $row): self
    {
        $defaultParams = [];
        if (isset($row['default_params']) && is_string($row['default_params'])) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($row['default_params'], true) ?? [];
            $defaultParams = $decoded;
        } elseif (isset($row['default_params']) && is_array($row['default_params'])) {
            /** @var array<string, mixed> $defaultParams */
            $defaultParams = $row['default_params'];
        }

        $supportedModules = null;
        if (isset($row['supported_modules']) && is_string($row['supported_modules'])) {
            /** @var array<string> $decodedMods */
            $decodedMods = json_decode($row['supported_modules'], true) ?? [];
            $supportedModules = $decodedMods;
        } elseif (isset($row['supported_modules']) && is_array($row['supported_modules'])) {
            /** @var array<string> $supportedModules */
            $supportedModules = $row['supported_modules'];
        }

        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['name'] ?? ''),
            (string) ($row['label'] ?? ''),
            (string) ($row['category'] ?? 'overview'),
            (string) ($row['widget_type'] ?? 'custom'),
            isset($row['handler_class']) && $row['handler_class'] !== '' ? (string) $row['handler_class'] : null,
            (bool) ($row['is_global'] ?? 1),
            $supportedModules,
            (int) ($row['default_w'] ?? 6),
            (int) ($row['default_h'] ?? 6),
            (int) ($row['min_w'] ?? 2),
            (int) ($row['max_w'] ?? 12),
            (int) ($row['min_h'] ?? 2),
            (int) ($row['max_h'] ?? 24),
            (bool) ($row['is_resizable'] ?? 1),
            (bool) ($row['is_movable'] ?? 1),
            (bool) ($row['is_active'] ?? 1),
            (bool) ($row['is_system'] ?? 0),
            isset($row['description']) && $row['description'] !== '' ? (string) $row['description'] : null,
            $defaultParams
        );
    }

    /**
     * Checks if this widget is allowed on the specified module.
     *
     * @param string $moduleName Target module name.
     * @return bool True if permitted.
     */
    public function isAllowedOnModule(string $moduleName): bool
    {
        if ($this->isGlobal) {
            return true;
        }

        return $this->supportedModules !== null && in_array($moduleName, $this->supportedModules, true);
    }
}
