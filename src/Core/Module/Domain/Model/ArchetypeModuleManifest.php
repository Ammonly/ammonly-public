<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Domain\Contract\ArchetypeModuleManifestInterface;
use App\Core\Module\Domain\Contract\UiTypeProviderManifestInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Immutable value object representing an archetype or reference-derived module manifest.
 */
final readonly class ArchetypeModuleManifest implements
    ArchetypeModuleManifestInterface,
    UiTypeProviderManifestInterface
{
    private const string SUFFIX_RECORD = ' record';

    private string $routeUrl;
    private string $tableName;
    private string $tableAlias;
    private string $apiEndpoint;
    /** @var array<string, string> */
    private array $permissions;
    /** @var array{parent: string, parent_label?: string, sort_order?: int, icon?: string, route?: string} */
    private array $menu;

    /**
     * @param string $name Unique machine name (e.g. 'suppliers').
     * @param string $label Human readable display label.
     * @param string $archetype Archetype template ('crud', 'dictionary', etc.).
     * @param string|null $referenceModule Reference module to inherit from.
     * @param array<string, array<string, mixed>> $declaredFields Explicitly declared fields.
     * @param list<array<string, mixed>> $declaredSections Explicitly declared form/tab sections.
     * @param list<array<string, mixed>> $declaredFilters Explicitly declared DataGrid filters.
     * @param string|null $routeUrl Web route URL (defaults to /{name}).
     * @param string $iconClass Icon class (defaults to 'bi bi-box').
     * @param string $version Semantic version.
     * @param int|null $id Optional static module ID.
     * @param string|null $tableName Dedicated table name.
     * @param string|null $tableAlias SQL alias for queries.
     * @param string|null $apiEndpoint REST/HTMX endpoint.
     * @param list<string> $dependencies Required modules list.
     * @param list<string> $allowedProfiles Allowed profiles.
     * @param array{code: string, field_key?: string, pattern?: string, leading_zeros?: int}|null $prefix
     * @param array{parent: string, parent_label?: string, sort_order?: int, icon?: string}|null $menu
     * @param array<string, string> $permissions Granular permissions dictionary.
     * @param array<string, mixed> $settings Module-specific settings defaults.
     * @param list<array<string, mixed>> $cron Dedicated cron tasks.
     * @param list<string> $layoutVariants Supported layout variants.
     * @param array<string, array<string, mixed>> $parameterSchema Declarative parameter schema.
     * @param array{mode: string, ttl: int, tags: list<string>} $cachePolicy Cache configuration.
     * @param array{
     *     tour_id: string,
     *     title: string,
     *     steps: list<array{target: string, title: string, content: string, position?: string}>
     * }|null $guidedTour
     */
    public function __construct(
        private string $name,
        private string $label,
        private string $archetype = 'crud',
        private ?string $referenceModule = null,
        private array $declaredFields = [],
        private array $declaredSections = [],
        private array $declaredFilters = [],
        ?string $routeUrl = null,
        private string $iconClass = 'bi bi-box',
        private string $version = '1.0.0',
        private ?int $id = null,
        ?string $tableName = null,
        ?string $tableAlias = null,
        ?string $apiEndpoint = null,
        private array $dependencies = [],
        private array $allowedProfiles = [],
        private ?array $prefix = null,
        ?array $menu = null,
        array $permissions = [],
        private array $settings = [],
        private array $cron = [],
        private array $layoutVariants = ['default'],
        private array $parameterSchema = [],
        private array $cachePolicy = ['mode' => 'none', 'ttl' => 0, 'tags' => []],
        private ?array $guidedTour = null,
        private ?string $tier = null,
        private ?bool $isSchemaLess = null,
        private array $tierModules = [],
        private string $defaultView = 'list',
        private bool $hasList = true,
        private bool $hasGrid = true,
        private bool $hasTree = false,
        private bool $hasCalendar = false,
        private bool $hasKanban = false,
        private array $widgets = [],
        private array $requirements = [],
        private bool $isConfiguration = false,
        private array $assets = [],
        private array $uitypes = [],
        private ?string $pack = null
    ) {
        $cleanName = str_replace('_', '-', $this->name);
        $this->routeUrl = $routeUrl ?? ('/' . $cleanName);
        $resolvedTier = ($this->tier !== null && trim($this->tier) !== '')
            ? AppTier::tryFromProfile($this->tier)
            : null;
        $tierPrefix = $resolvedTier !== null ? $resolvedTier->prefix() : AppTier::from('workspace')->prefix();
        $this->tableName = $tableName ?? ($this->isSchemaLess ? '' : ($tierPrefix . 'mod_' . $this->name . '_records'));
        $this->tableAlias = $tableAlias ?? (string) preg_replace('/^([a-z0-9]{1,3}).*$/i', '$1', $this->name);
        $this->apiEndpoint = $apiEndpoint ?? ('/api/v1/engine/' . $this->name . '/list');
        $this->menu = $menu ?? [
            'parent' => 'crm',
            'parent_label' => 'CRM',
            'sort_order' => 50,
            'icon' => $this->iconClass,
            'route' => $this->routeUrl,
        ];
        $this->permissions = !empty($permissions) ? $permissions : [
            'access' => 'Access ' . $this->name . ' module',
            'create' => 'Create ' . $this->name . self::SUFFIX_RECORD,
            'edit' => 'Edit ' . $this->name . self::SUFFIX_RECORD,
            'delete' => 'Delete ' . $this->name . self::SUFFIX_RECORD,
        ];
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return 'crud';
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

    public function getTableName(): string
    {
        return $this->tableName;
    }

    public function getTableAlias(): string
    {
        return $this->tableAlias;
    }

    public function getRouteUrl(): string
    {
        return $this->routeUrl;
    }

    public function getApiEndpoint(): string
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

    public function getMenu(): array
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
        if ($this->isSchemaLess !== null) {
            return $this->isSchemaLess;
        }

        if ($this->tableName === '' || $this->tableName === '0') {
            return true;
        }

        return str_contains($this->tableName, '_core_');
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

    public function getArchetype(): string
    {
        return $this->archetype;
    }

    public function getReferenceModule(): ?string
    {
        return $this->referenceModule;
    }

    public function getDeclaredFields(): array
    {
        return $this->declaredFields;
    }

    public function getDeclaredSections(): array
    {
        return $this->declaredSections;
    }

    public function getDeclaredFilters(): array
    {
        return $this->declaredFilters;
    }

    public function hasDeclaredField(string $fieldName): bool
    {
        return array_key_exists($fieldName, $this->declaredFields);
    }

    public function isArchetype(): bool
    {
        return true;
    }

    public function getTier(): string
    {
        if ($this->tier !== null && trim($this->tier) !== '') {
            return AppTier::tryFromProfile($this->tier)?->profileName() ?? $this->tier;
        }

        $extracted = TierRegistry::extractTablePrefix($this->tableName);
        if ($extracted !== null) {
            $matched = AppTier::tryFromPrefix($extracted);
            if ($matched !== null) {
                return $matched->profileName();
            }
        }

        return AppTier::workspace()->profileName();
    }

    public function getPack(): ?string
    {
        return $this->pack;
    }

    public function getDescription(): ?string
    {
        return null;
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
        return [];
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
