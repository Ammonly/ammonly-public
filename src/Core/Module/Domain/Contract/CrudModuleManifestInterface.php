<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for business/CRUD module manifests.
 */
interface CrudModuleManifestInterface extends ExtensionManifestInterface
{
    /**
     * Optional static module ID.
     */
    public function getId(): ?int;

    /**
     * Main database table name (null for schema-less modules like Dashboard).
     */
    public function getTableName(): ?string;

    /**
     * SQL alias for table queries (e.g. 'cmp' for companies).
     */
    public function getTableAlias(): ?string;

    /**
     * Web route URL for module index (e.g. '/companies').
     */
    public function getRouteUrl(): string;

    /**
     * REST API endpoint or HTMX endpoint.
     */
    public function getApiEndpoint(): ?string;

    /**
     * Bootstrap icon class (e.g. 'bi bi-building').
     */
    public function getIconClass(): string;

    /**
     * Sequence numbering prefix configuration.
     *
     * @return array{
     *     code: string,
     *     field_key?: string,
     *     name?: string,
     *     pattern?: string,
     *     leading_zeros?: int,
     *     current_number?: int
     * }|null
     */
    public function getPrefix(): ?array;

    /**
     * Navigation menu configuration.
     *
     * @return array{
     *     parent: string,
     *     parent_label?: string,
     *     parent_icon?: string,
     *     sort_order?: int,
     *     icon?: string,
     *     route?: string
     * }|null
     */
    public function getMenu(): ?array;

    /**
     * Granular permissions dictionary (key => description).
     *
     * @return array<string, string>
     */
    public function getPermissions(): array;

    /**
     * Module-specific platform settings default values.
     *
     * @return array<string, mixed>
     */
    public function getSettings(): array;

    /**
     * CRON background jobs configuration for this module.
     *
     * @return list<array<string, mixed>>
     */
    public function getCron(): array;

    /**
     * Returns true if module does not have a dedicated DDL table.
     */
    public function isSchemaLess(): bool;

    /**
     * Supported alternative layout variants (e.g. ['default', 'compact', 'card', 'table']).
     *
     * @return list<string>
     */
    public function getLayoutVariants(): array;

    /**
     * Declarative parameter schema dictionary for configurable module options.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getParameterSchema(): array;

    /**
     * Module-level cache strategy and invalidation tags.
     *
     * @return array{
     *     mode: string,
     *     ttl: int,
     *     tags: list<string>
     * }
     */
    public function getCachePolicy(): array;

    /**
     * Optional interactive onboarding guided tour configuration.
     *
     * @return array{
     *     tour_id: string,
     *     title: string,
     *     steps: list<array{target: string, title: string, content: string, position?: string}>
     * }|null
     */
    public function getGuidedTour(): ?array;

    /**
     * Architectural tier ('panel', 'helpdesk', 'crm').
     */
    public function getTier(): string;

    /**
     * Domain module pack folder (e.g. 'Start', 'Sales', 'Ecommerce').
     */
    public function getPack(): ?string;

    /**
     * Optional detailed module description.
     */
    public function getDescription(): ?string;

    /**
     * Default presentation view ('list', 'grid', 'calendar', 'kanban').
     */
    public function getDefaultView(): string;

    /**
     * Whether module provides a standard list view.
     */
    public function hasList(): bool;

    /**
     * Whether module provides a Gridstack / widget view.
     */
    public function hasGrid(): bool;

    /**
     * Whether module provides a calendar view.
     */
    public function hasCalendar(): bool;

    /**
     * Whether module provides a kanban view.
     */
    public function hasKanban(): bool;

    /**
     * Whether module provides a tree/structure view.
     */
    public function hasTree(): bool;

    /**
     * Dedicated toolbar or bulk action configurations.
     *
     * @return list<array<string, mixed>>
     */
    public function getActions(): array;

    /**
     * Per-tier target module/system_key mapping for multi-tier manageable modules.
     *
     * @return array<string, string>
     */
    public function getTierModules(): array;

    /**
     * Declarative layout widgets provisioned by this module.
     *
     * @return list<array<string, mixed>>
     */
    public function getWidgets(): array;

    /**
     * Preflight installation and update requirements (e.g. min_php, min_core_version, allow_downgrade).
     *
     * @return array<string, mixed>
     */
    public function getRequirements(): array;

    /**
     * Whether this module is a Panel-only configuration module forbidden on user workload tiers.
     */
    public function isConfiguration(): bool;

    /**
     * Declarative module assets and capability flags persisted to `assets_json`.
     *
     * @return array<string, mixed>
     */
    public function getAssets(): array;
}
