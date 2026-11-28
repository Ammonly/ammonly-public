<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for template & theme packages installed strictly as CRUD records in `view_templates` (#1080).
 */
interface TemplatePackageManifestInterface extends ExtensionManifestInterface
{
    /**
     * Internal theme identifier (e.g. 'tabler', 'storefront_pro').
     */
    public function getThemeName(): string;

    /**
     * Frontend assets bundle (CSS and JS files).
     *
     * @return array{css?: list<string>, js?: list<string>}
     */
    public function getAssets(): array;

    /**
     * Supported layout widget region codes.
     *
     * @return list<string>
     */
    public function getRegions(): array;

    /**
     * Explicit layout position records for `core_layout_records`.
     *
     * @return list<array{id?: int, theme_name?: string, position_code: string, display_name?: string}>
     */
    public function getPositions(): array;

    /**
     * Default block assignments for `core_layout_assignments`.
     *
     * @return list<array{id?: int, position_id: int, block_class: string, sort_order?: int, is_active?: int}>
     */
    public function getAssignments(): array;

    /**
     * Concrete view template records installed into `core_view_template_records` (#1080).
     *
     * @return list<array<string, mixed>>
     */
    public function getViewTemplates(): array;
}
