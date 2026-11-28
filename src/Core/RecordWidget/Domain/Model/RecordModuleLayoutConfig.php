<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable value object holding module-level record widget visibility and GridStack layout defaults.
 *
 * @package App\Core\RecordWidget\Domain\Model
 */
final readonly class RecordModuleLayoutConfig
{
    /**
     * @param string                                                        $moduleName     Module machine name.
     * @param list<string>                                                  $hiddenWidgets  List of hidden IDs.
     * @param array<string, array{x: int, y: int, w: int, h: int}>          $layout         Initial coordinates.
     * @param bool                                                          $hideTabHeaders Hide tabs toolbar.
     */
    public function __construct(
        public string $moduleName,
        public array  $hiddenWidgets = [],
        public array  $layout = [],
        public bool   $hideTabHeaders = false,
    ) {
    }

    /**
     * Checks whether a widget is hidden by default in this module layout.
     *
     * @param string $widgetId Widget DOM or machine ID.
     * @return bool True if hidden by default.
     */
    public function isWidgetHidden(string $widgetId): bool
    {
        return in_array($widgetId, $this->hiddenWidgets, true);
    }

    /**
     * Retrieves default grid coordinates and dimensions for a specific widget.
     *
     * @param string $widgetId Widget DOM or machine ID.
     * @return array{x: int, y: int, w: int, h: int}|null Layout dimensions or null.
     */
    public function getWidgetLayout(string $widgetId): ?array
    {
        return $this->layout[$widgetId] ?? null;
    }

    /**
     * Serializes layout map into a safe JSON string for Twig HTML attributes.
     *
     * @return string JSON-encoded layout string.
     */
    public function getLayoutJson(): string
    {
        if (empty($this->layout)) {
            return '{}';
        }

        $flags = 15 | JSON_THROW_ON_ERROR;
        try {
            return json_encode($this->layout, $flags);
        } catch (\JsonException) {
            return '{}';
        }
    }

    /**
     * Serializes hidden widgets list into a safe JSON string for Twig HTML attributes.
     *
     * @return string JSON-encoded hidden widgets array.
     */
    public function getHiddenWidgetsJson(): string
    {
        $flags = 15 | JSON_THROW_ON_ERROR;
        try {
            return json_encode($this->hiddenWidgets, $flags);
        } catch (\JsonException) {
            return '[]';
        }
    }
}
