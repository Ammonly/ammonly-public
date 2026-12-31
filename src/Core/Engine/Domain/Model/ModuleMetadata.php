<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Domain\Model\Support\ModuleFeaturesTrait;
use App\Core\Engine\Domain\Model\Support\ModuleMetadataHydrator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Module Metadata Value Object.
 *
 * Immutable value object representing a system module catalog record
 * from `{prefix}core_module_records`. Drives the central engine logic.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class ModuleMetadata implements ResettableCacheInterface
{
    use ModuleFeaturesTrait;

    /** @var string Default fallback module icon. */
    public const string DEFAULT_ICON = 'bi bi-box-seam';

    public const string GANTT_LABEL = 'Gantt Chart';
    public const string GANTT_ICON = 'bi bi-bar-chart-steps';
    public const string CARDS_LABEL = 'Cards';
    public const string CARDS_ICON = 'bi bi-person-vcard';

    /**
     * ModuleMetadata constructor.
     *
     * @param array<int, array<string, mixed>> $extensionTabs   Registered spatial extension tabs.
     * @param list<int|string>                 $allowedHosts    Target hosts where module is enabled.
     * @param array<string, string>            $tierModules     Per-tier target module mapping.
     * @param array<string, mixed>             $assets          Declarative CSS/JS/UI config from assets_json.
     * @param array<string, mixed>             $calendarConfig  Declarative calendar projection config.
     * @param array<string, mixed>             $kanbanConfig    Declarative kanban board config.
     * @param array<string, mixed>             $geocodingConfig Declarative geocoding/map config.
     * @param list<string>                     $routeAliases    Declarative route aliases.
     */
    public function __construct(
        public readonly int     $id,
        public readonly string  $type,
        public readonly string  $name,
        public readonly string  $label,
        public readonly string  $routeUrl,
        public readonly string  $apiEndpoint,
        public readonly string  $iconClass,
        public readonly string  $version,
        public readonly bool    $isActive,
        public readonly string  $description,
        public readonly string  $tableName,
        public readonly string  $tableAlias,
        public readonly string  $primaryKey,
        public readonly bool    $hasList = true,
        public readonly bool    $hasGrid = true,
        public readonly bool    $hasCalendar = false,
        public readonly bool    $hasKanban = false,
        public readonly ?string $kanbanFieldName = null,
        public readonly bool    $hasGantt = false,
        public readonly bool    $hasLineItems = false,
        public readonly bool    $hasTree = false,
        public readonly string  $defaultView = 'list',
        public readonly string  $defaultCreateMode = 'standard',
        public readonly string  $createPresentationMode = 'page',
        public readonly array   $extensionTabs = [],
        public readonly array   $allowedHosts = [],
        public readonly string  $tier = 'panel',
        public readonly bool    $isPanelManaged = false,
        public readonly array   $tierModules = [],
        public readonly bool    $isControlPlaneOnly = false,
        public readonly bool    $isConfiguration = false,
        public readonly bool    $hasNestedSet = false,
        public readonly bool    $hasEmailThread = false,
        public readonly ?string $workspacePartial = null,
        public readonly array   $assets = [],
        public readonly array   $calendarConfig = [],
        public readonly array   $kanbanConfig = [],
        public readonly array   $geocodingConfig = [],
        public readonly array   $routeAliases = [],
        public readonly bool    $hasCards = false,
        public readonly array   $cardsConfig = [],
    ) {
    }

    /** Checks whether this module requires superuser access. */
    public function requiresSuperuserAccess(): bool
    {
        return $this->type === 'dynamic' && $this->name !== 'dashboard';
    }

    /** Checks whether this module applies owner-based record scoping. */
    public function hasOwnerScope(): bool
    {
        return $this->type === 'crud';
    }

    /** Checks whether write operations (create/update/delete) are allowed. */
    public function isWritable(): bool
    {
        return $this->type === 'crud';
    }

    /** Resolves application tier for this module. */
    public function getTier(): AppTier
    {
        $prefix = TierRegistry::extractTablePrefix($this->tableName);
        if ($prefix !== null) {
            $fromPrefix = AppTier::tryFromPrefix($prefix);
            if ($fromPrefix !== null) {
                return $fromPrefix;
            }
        }

        return AppTier::tryFromProfile($this->tier)
            ?? AppTier::tryFromPrefix($this->tableName)
            ?? AppTier::controlPlane();
    }

    public function isUserModule(): bool
    {
        return $this->getTier()->hasCapability('workspace')
            || str_starts_with($this->tableName, AppTier::PREFIX_WORKSPACE);
    }

    public function isControlPlane(): bool { return $this->getTier()->isControlPlane(); }

    public function isPanel(): bool { return $this->isControlPlane(); }

    public function isWorkspace(): bool { return $this->getTier()->hasCapability('workspace'); }

    public function isCms(): bool
    {
        $tier = $this->getTier();

        return $tier->hasCapability('cms') || $tier->descriptor()->exposesGuestPlane();
    }

    public function isPanelManaged(): bool { return $this->isPanelManaged; }

    public function supportsTicketEmailPreview(): bool
    {
        if ($this->name !== 'tickets' && !str_ends_with($this->name, '_tickets')) {
            return false;
        }

        return $this->hasEmailThread
            || $this->getTier()->hasCapability('company_isolation')
            || $this->getTier()->hasCapability('workspace')
            || TierRegistry::extractTablePrefix($this->tableName) === null;
    }

    public function hasTierSwitcher(): bool
    {
        return $this->isPanelManaged || $this->tierModules !== [];
    }

    /** @return array<string, string> */
    public function getTierModules(): array
    {
        if ($this->tierModules !== []) {
            return $this->tierModules;
        }
        if ($this->isPanelManaged) {
            $map = [];
            foreach (TierRegistry::names() as $tierName) {
                $map[$tierName] = $this->name;
            }

            return $map;
        }
        return [];
    }

    public function resolveTierModuleKey(AppTier|string $tier): string
    {
        $tierObj = $tier instanceof AppTier ? $tier : AppTier::tryFromProfile(strtolower(trim($tier)));
        $tierKey = $tierObj !== null ? $tierObj->value : strtolower(trim((string) $tier));
        $map = $this->getTierModules();

        return $map[$tierKey] ?? $this->name;
    }

    /** Checks whether this module has active spatial extension tabs in block 8/12. */
    public function hasExtensionTabs(string $viewMode = ''): bool
    {
        if ($viewMode === '') {
            return !empty($this->extensionTabs);
        }
        foreach ($this->extensionTabs as $tab) {
            $views = $tab['views'] ?? ['all'];
            if (in_array($viewMode, $views, true) || in_array('all', $views, true)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int, array<string, mixed>> List of matching extension tabs. */
    public function getExtensionTabs(string $viewMode = ''): array
    {
        if ($viewMode === '') {
            return $this->extensionTabs;
        }
        return array_values(array_filter($this->extensionTabs, static function (array $tab) use ($viewMode): bool {
            $views = $tab['views'] ?? ['all'];
            return in_array($viewMode, $views, true) || in_array('all', $views, true);
        }));
    }

    /**
     * Returns a clone of this metadata instance with additional extension tabs merged.
     *
     * @param array<int, array<string, mixed>> $additionalTabs Additional extension tabs.
     * @return self New instance with merged tabs.
     */
    #[\NoDiscard]
    public function withMergedExtensionTabs(array $additionalTabs): self
    {
        if ($additionalTabs === []) {
            return $this;
        }

        $current = $this->extensionTabs;
        $timelineTab = null;
        $tabMap = [];

        foreach ($current as $tab) {
            $tid = (string) ($tab['id'] ?? '');
            if ($tid === '') {
                continue;
            }
            if ($tid === 'timeline') {
                $timelineTab = $tab;
            } else {
                $tabMap[$tid] = $tab;
            }
        }

        foreach ($additionalTabs as $addTab) {
            $tid = (string) ($addTab['id'] ?? '');
            if ($tid === '') {
                continue;
            }
            if ($tid === 'timeline') {
                $timelineTab = $addTab;
            } else {
                $tabMap[$tid] = $addTab;
            }
        }

        $merged = array_values($tabMap);
        if ($timelineTab !== null) {
            $merged[] = $timelineTab;
        }

        return $this->cloneWith(['extensionTabs' => $merged]);
    }

    #[\NoDiscard]
    public function withTableAlias(string $tableAlias): self { return $this->cloneWith(['tableAlias' => $tableAlias]); }

    /** Checks whether this module opens create forms in quick mode by default. */
    public function isQuickCreateDefault(): bool { return $this->defaultCreateMode === 'quick'; }

    /** Checks whether this module presents create forms in a docked drawer/sidebar. */
    public function isDrawerPresentationDefault(): bool { return $this->createPresentationMode === 'drawer'; }

    /** Checks whether this module presents create forms in a dedicated full page. */
    public function isPagePresentationDefault(): bool { return $this->createPresentationMode === 'page'; }

    /** Returns a valid icon class for the module with default fallback. */
    public function getIconClass(): string { return $this->iconClass !== '' ? $this->iconClass : self::DEFAULT_ICON; }

    /** Checks whether this module supports the Business Cards view. */
    public function supportsCards(): bool
    {
        if ($this->hasCards || !empty($this->assets['has_cards']) || $this->cardsConfig !== []) {
            return true;
        }
        if (array_key_exists('has_cards', $this->assets) && !$this->assets['has_cards']) {
            return false;
        }
        $prefix = TierRegistry::extractTablePrefix($this->tableName);
        $afterPrefix = $prefix !== null ? substr($this->tableName, strlen($prefix)) : '';

        return $prefix !== null
            && $this->type === 'crud'
            && $this->hasList
            && !$this->isConfiguration
            && !$this->hasTree
            && preg_match('/^(?:core|sys|log|logs)_/', $afterPrefix) !== 1;
    }

    /** @return array<int, array{id: string, label: string, icon: string}> */
    public function getAvailableViews(): array
    {
        $views = [];
        if ($this->hasList) {
            $views[] = ['id' => 'list', 'label' => 'List', 'icon' => 'bi bi-list-ul'];
        }
        if ($this->supportsCards()) {
            $views[] = ['id' => 'cards', 'label' => self::CARDS_LABEL, 'icon' => self::CARDS_ICON];
        }
        if ($this->hasGrid) {
            $views[] = ['id' => 'grid', 'label' => 'Grid', 'icon' => 'bi bi-grid-3x3-gap-fill'];
        }
        if ($this->hasCalendar) {
            $views[] = ['id' => 'calendar', 'label' => 'Calendar', 'icon' => 'bi bi-calendar3'];
        }
        if ($this->hasKanban) {
            $views[] = ['id' => 'kanban', 'label' => 'Kanban', 'icon' => 'bi bi-kanban'];
        }
        if ($this->hasGantt) {
            $views[] = ['id' => 'gantt', 'label' => self::GANTT_LABEL, 'icon' => self::GANTT_ICON];
        }
        if ($this->hasTree) {
            [$defTreeLabel, $defTreeIcon] = \App\Core\RecordView\Domain\Service\RecordViewLabelCatalog
                ::resolveCollectionTree($this->name);
            $treeLabel = $this->getAssetString('tree_label', $defTreeLabel);
            $treeIcon = $this->getAssetString('tree_icon', $defTreeIcon);
            $views[] = ['id' => 'tree', 'label' => $treeLabel, 'icon' => $treeIcon];
        }

        return $views;
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return (new ModuleMetadataHydrator())->hydrateFromRow($row);
    }

    public function isAvailableForHost(int $hostId): bool
    {
        if ($this->allowedHosts === []) {
            return true;
        }

        return in_array($hostId, $this->allowedHosts, true)
            || in_array((string) $hostId, $this->allowedHosts, true);
    }

    /**
     * Resolves the canonical table name considering the active tier for multi-tier manageable modules.
     */
    public function resolveTableName(?AppTier $tier = null): string
    {
        if ($tier === null || !$this->hasTierSwitcher() || $this->tableName === '') {
            return $this->tableName;
        }
        if (TierRegistry::extractTablePrefix($this->tableName) !== null) {
            return TierRegistry::replaceTablePrefix($this->tableName, $tier->prefix());
        }

        return $this->tableName;
    }

    /** Clones the module metadata with a different physical database table name. */
    #[\NoDiscard]
    public function withTableName(string $tableName): self
    {
        return $this->cloneWith(['tableName' => $tableName]);
    }

    /** Clones the module metadata with overridden tree-view availability and default view mode. */
    #[\NoDiscard]
    public function withTreeViewState(bool $hasTree, string $defaultView): self
    {
        return $this->cloneWith(['hasTree' => $hasTree, 'defaultView' => $defaultView]);
    }

    /** @param array<string, mixed> $overrides */
    private function cloneWith(array $overrides): self
    {
        return new self(...array_merge(get_object_vars($this), $overrides));
    }
}
