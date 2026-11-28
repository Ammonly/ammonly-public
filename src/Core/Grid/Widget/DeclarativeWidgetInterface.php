<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for self-describing widgets declaring their own catalog metadata and default layout placement.
 *
 * Unifies widget architecture so that every widget is a single, strongly-typed PascalCase
 * [Name]WidgetRenderer class rather than fragmented snake_case array files.
 *
 * @package App\Core\Grid\Widget
 */
interface DeclarativeWidgetInterface extends WidgetRendererInterface
{
    /**
     * Returns baseline catalog metadata, default dimensions, permissions and placement configuration.
     *
     * @return array{
     *     name: string,
     *     label: string,
     *     category: string,
     *     handler_class: class-string<WidgetRendererInterface>,
     *     default_w: int,
     *     default_h: int,
     *     min_w: int,
     *     max_w: int,
     *     min_h: int,
     *     max_h: int,
     *     is_resizable: int,
     *     is_movable: int,
     *     is_active: int,
     *     is_system: int,
     *     description: string,
     *     source_module?: string,
     *     allowed_profiles?: list<string>,
     *     target_placement?: string,
     *     default_params?: array<string, mixed>,
     *     default_placement?: array{
     *         target?: string,
     *         module_name?: string,
     *         width?: int,
     *         height?: int,
     *         pos_x?: int,
     *         pos_y?: int,
     *         is_active?: int
     *     }
     * }
     */
    public static function getWidgetDefinition(): array;
}
