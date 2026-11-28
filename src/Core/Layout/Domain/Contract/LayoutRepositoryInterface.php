<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Layout Repository Domain Contract.
 *
 * Provides abstraction for querying assigned layout blocks and UI/CMS plugin definitions.
 *
 * @package App\Core\Layout\Domain\Contract
 */
interface LayoutRepositoryInterface
{
    /**
     * Fetches active assigned block class names for given position and theme.
     *
     * @param string $positionCode Layout position code (e.g. 'sidebar-left', 'header-top').
     * @param string $themeName    Theme name (e.g. 'authenticated').
     * @return array<int, string> List of fully-qualified block class names.
     */
    public function findBlocksForPosition(string $positionCode, string $themeName): array;

    /**
     * Fetches active UI/CMS plugin definitions assigned to the given position and theme.
     *
     * @param string $positionCode Layout position code.
     * @param string $themeName    Theme name or '*' wildcard.
     * @return list<array<string, mixed>>
     */
    public function findPluginsForPosition(string $positionCode, string $themeName = '*'): array;

    /**
     * Fetches a single UI/CMS plugin definition by its `widget_key`.
     *
     * @param string $widgetKey Unique plugin key.
     * @return array<string, mixed>|null
     */
    public function findPluginByKey(string $widgetKey): ?array;

    /**
     * Indicates whether any active layout plugins/widgets are configured in storage.
     */
    public function hasConfiguredWidgets(): bool;
}
