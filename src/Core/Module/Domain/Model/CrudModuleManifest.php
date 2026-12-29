<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Module\Domain\Contract\UiTypeProviderManifestInterface;

/**
 * Immutable value object representing a CRUD/business module manifest.
 */
final readonly class CrudModuleManifest implements CrudModuleManifestInterface, UiTypeProviderManifestInterface
{
    /**
     * @param string $name Unique machine name (e.g. 'companies').
     * @param string $label Human readable display label.
     * @param string $routeUrl Module route (e.g. '/companies').
     * @param string $iconClass Icon class (e.g. 'bi bi-building').
     * @param string $version Semantic version.
     * @param int|null $id Optional static module ID.
     * @param string|null $tableName Dedicated table name (null for schema-less).
     * @param string|null $tableAlias SQL alias for queries.
     * @param string|null $apiEndpoint REST/HTMX endpoint.
     * @param list<string> $dependencies Required modules list.
     * @param list<string> $allowedProfiles Allowed profiles ('admin', 'user', or empty).
     * @param array{
     *     code: string,
     *     field_key?: string,
     *     name?: string,
     *     pattern?: string,
     *     leading_zeros?: int,
     *     current_number?: int
     * }|null $prefix Sequence numbering prefix.
     * @param array{
     *     parent: string,
     *     parent_label?: string,
     *     parent_icon?: string,
     *     sort_order?: int,
     *     icon?: string,
     *     route?: string
     * }|null $menu Navigation menu configuration.
     * @param array<string, string> $permissions Granular permissions dictionary.
     * @param array<string, mixed> $settings Module-specific settings defaults.
     * @param list<array<string, mixed>> $cron Dedicated cron tasks.
     * @param string $type Module type (default 'crud').
     * @param list<string> $layoutVariants Supported layout variants.
     * @param array<string, array<string, mixed>> $parameterSchema Declarative parameter schema.
     * @param array{mode: string, ttl: int, tags: list<string>} $cachePolicy Cache configuration.
     * @param array{tour_id: string, title: string, steps: list<array<string, mixed>>}|null $guidedTour
     */
    public function __construct(
        private string $name,
        private string $label,
        private string $routeUrl,
        private string $iconClass = 'bi bi-box',
        private string $version = '1.0.0',
        private ?int $id = null,
        private ?string $tableName = null,
        private ?string $tableAlias = null,
        private ?string $apiEndpoint = null,
        private array $dependencies = [],
        private array $allowedProfiles = [],
        private ?array $prefix = null,
        private ?array $menu = null,
        private array $permissions = [],
        private array $settings = [],
        private array $cron = [],
        private string $type = 'crud',
        private array $layoutVariants = ['default'],
        private array $parameterSchema = [],
        private array $cachePolicy = ['mode' => 'none', 'ttl' => 0, 'tags' => []],
        private ?array $guidedTour = null,
        private string $tier = 'panel',
        private ?string $description = null,
        private string $defaultView = 'list',
        private bool $hasList = true,
        private bool $hasGrid = true,
        private bool $hasCalendar = false,
        private bool $hasKanban = false,
        private bool $hasTree = false,
        private array $actions = [],
        private array $tierModules = [],
        private array $widgets = [],
        private array $requirements = [],
        private bool $isConfiguration = false,
        private array $assets = [],
        private array $uitypes = [],
        private ?string $pack = null
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getDependencies(): array
    {
        return $this->dependencies;
    }

    public function getAllowedProfiles(): array
    {
        return $this->allowedProfiles;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTableName(): ?string
    {
        return $this->tableName;
    }

    public function getTableAlias(): ?string
    {
        return $this->tableAlias;
    }

    public function getRouteUrl(): string
    {
        return $this->routeUrl;
    }

    public function getApiEndpoint(): ?string
    {
        return $this->apiEndpoint;
    }

    public function getIconClass(): string
    {
        return $this->iconClass;
    }

    public function getPrefix(): ?array
    {
        return $this->prefix;
    }

    public function getMenu(): ?array
    {
        return $this->menu;
    }

    public function getPermissions(): array
    {
        return $this->permissions;
    }

    public function getSettings(): array
    {
        return $this->settings;
    }

    public function getCron(): array
    {
        return $this->cron;
    }

    public function isSchemaLess(): bool
    {
        return $this->tableName === null || $this->tableName === '';
    }

    public function getLayoutVariants(): array
    {
        return $this->layoutVariants;
    }

    public function getParameterSchema(): array
    {
        return $this->parameterSchema;
    }

    public function getCachePolicy(): array
    {
        return $this->cachePolicy;
    }

    public function getGuidedTour(): ?array
    {
        return $this->guidedTour;
    }

    public function getTier(): string
    {
        return $this->tier;
    }

    public function getPack(): ?string
    {
        return $this->pack;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getDefaultView(): string
    {
        return $this->defaultView;
    }

    public function hasList(): bool
    {
        return $this->hasList;
    }

    public function hasGrid(): bool
    {
        return $this->hasGrid;
    }

    public function hasCalendar(): bool
    {
        return $this->hasCalendar;
    }

    public function hasKanban(): bool
    {
        return $this->hasKanban;
    }

    public function hasTree(): bool
    {
        return $this->hasTree;
    }

    public function getActions(): array
    {
        return $this->actions;
    }

    public function getTierModules(): array
    {
        return $this->tierModules;
    }

    public function getWidgets(): array
    {
        return $this->widgets;
    }

    public function getRequirements(): array
    {
        return $this->requirements;
    }

    public function isConfiguration(): bool
    {
        return $this->isConfiguration;
    }

    public function getAssets(): array
    {
        return $this->assets;
    }

    /** @inheritDoc */
    public function getUiTypes(): array
    {
        return $this->uitypes;
    }
}
