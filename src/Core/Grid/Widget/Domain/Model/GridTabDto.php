<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Grid Tab Data Transfer Object.
 *
 * Represents an accessible widget tab displayed on the unified GRID/Dashboard toolbar.
 *
 * @package App\Core\Grid\Widget\Domain\Model
 */
final readonly class GridTabDto
{
    /**
     * @param string $moduleName Machine-readable module slug (e.g. 'dashboard', 'system_administrators').
     * @param string $label Display label for the tab.
     * @param string $iconClass Bootstrap/Remix icon CSS class.
     * @param string $url Target navigation URL when clicking the tab.
     * @param bool $isActive Whether this tab is currently selected/active.
     * @param bool $hasWidgets Whether the module currently has configured widgets.
     * @param int $widgetCount Total count of active widgets placed in this module grid.
     */
    public function __construct(
        public string $moduleName,
        public string $label,
        public string $iconClass,
        public string $url,
        public bool $isActive,
        public bool $hasWidgets,
        public int $widgetCount = 0,
        public ?int $tabId = null,
        public bool $isCustom = false,
    ) {
    }
}
