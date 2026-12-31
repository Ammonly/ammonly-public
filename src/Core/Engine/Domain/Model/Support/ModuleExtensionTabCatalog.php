<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\CoreSystemExtensionTabProvider;
use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\RecordTabDescriptor;

/**
 * Module Extension Tab Catalog.
 *
 * Resolves standard and domain-specific extension tabs using registered providers and declarative
 * module capabilities (`line_items`, `related_activities`, `audit_timeline`) normalized via
 * `RecordTabDescriptor`.
 *
 * @package App\Core\Engine\Domain\Model\Support
 */
final class ModuleExtensionTabCatalog
{
    /** @var list<ModuleExtensionTabProviderInterface> */
    private array $providers = [];

    /**
     * @param iterable<ModuleExtensionTabProviderInterface> $providers Custom tab providers.
     */
    public function __construct(iterable $providers = [])
    {
        foreach ($providers as $provider) {
            $this->registerProvider($provider);
        }

        if ($this->providers === []) {
            $this->registerDefaultProviders();
        }
    }

    /**
     * Registers an extension tab provider.
     */
    public function registerProvider(ModuleExtensionTabProviderInterface $provider): void
    {
        $this->providers[] = $provider;
    }

    /**
     * Resolves normalized extension tabs configuration for the specified module.
     *
     * @param string $name         Module machine name.
     * @param string $type         Module type (crud|dynamic).
     * @param bool   $hasLineItems Whether inventory items are supported.
     * @return array<int, array<string, mixed>> Extension tabs list.
     */
    public function resolveTabs(string $name, string $type, bool $hasLineItems = false): array
    {
        $extensionTabs = [];

        if ($hasLineItems || ModuleMetadata::matchesBootstrapCapability($name, 'line_items')) {
            $extensionTabs[] = [
                'id'                  => 'inventory_items',
                'label'               => 'Items',
                'category'            => 'app',
                'icon'                => 'bi bi-table',
                'partial'             => 'engine/partials/line_items_table_tab.twig',
                'has_add'             => true,
                'add_title'           => 'Add Item',
                'views'               => ['detail', 'edit', 'create'],
                'available_on_create' => true,
            ];
        }

        foreach ($this->providers as $provider) {
            if ($provider->supports($name)) {
                $extensionTabs = [...$extensionTabs, ...$provider->getTabs($name, $type)];
            }
        }

        if (ModuleMetadata::matchesBootstrapCapability($name, 'related_activities')) {
            $this->appendRelatedModuleTabs($extensionTabs);
        }

        $this->ensureTimelineTab($extensionTabs, $name, $type);

        return array_values(array_map(
            static fn(array $raw): array => RecordTabDescriptor::fromArray($raw)->toArray(),
            $extensionTabs
        ));
    }

    private function registerDefaultProviders(): void
    {
        /** @var list<string> $candidateClasses */
        $candidateClasses = [
            CoreSystemExtensionTabProvider::class,
            'App\\Modules\\Panel\\Identity\\Administrator\\Domain\\Extension\\AdministratorExtensionTabProvider',
            'App\\Modules\\Panel\\System\\Pdf\\Domain\\Extension\\PdfExtensionTabProvider',
            'App\\Modules\\Workspace\\Projects\\Projects\\Domain\\Extension\\ProjectsExtensionTabProvider',
            'App\\Modules\\Workspace\\Desk\\Documents\\Domain\\Extension\\DocumentsExtensionTabProvider',
            'App\\Modules\\Workspace\\Accounting\\CostInvoices\\Domain\\Extension\\'
                . 'CostInvoiceVerificationExtensionTabProvider',
            'App\\Modules\\Panel\\Identity\\Structure\\Domain\\Extension\\StructureExtensionTabProvider',
            'App\\Modules\\Workspace\\Start\\Users\\Domain\\Extension\\UserExtensionTabProvider',
            'App\\Modules\\Workspace\\Marketing\\Inquiries\\Domain\\Extension\\InquiriesExtensionTabProvider',
            'App\\Modules\\Workspace\\Desk\\Emails\\Domain\\Extension\\MailExtensionTabProvider',
            'App\\Modules\\Panel\\Automation\\SyncProfiles\\Domain\\Extension\\SyncProfileExtensionTabProvider',
            'App\\Modules\\Panel\\System\\LayoutWidgets\\Domain\\Extension\\CmsStudioExtensionTabProvider',
            'App\\Modules\\Workspace\\Logistics\\Warehouses\\Domain\\Extension\\'
                . 'CatalogWarehouseStockExtensionTabProvider',
            'App\\Modules\\Workspace\\Logistics\\Warehouses\\Domain\\Extension\\'
                . 'WarehouseStockItemsExtensionTabProvider',
        ];

        $this->providers = [];
        foreach ($candidateClasses as $candidateClass) {
            if (is_subclass_of($candidateClass, ModuleExtensionTabProviderInterface::class)) {
                $this->providers[] = new $candidateClass();
            }
        }
    }

    /**
     * Appends related comments, calendar, and work time tabs.
     *
     * @param array<int, array<string, mixed>> &$extensionTabs
     */
    private function appendRelatedModuleTabs(array &$extensionTabs): void
    {
        $extensionTabs[] = [
            'id'                  => 'related_comments',
            'label'               => 'Comments',
            'category'            => 'app',
            'icon'                => 'bi bi-chat-dots',
            'partial'             => 'engine/partials/related_comments_tab.twig',
            'has_add'             => true,
            'add_title'           => 'add_comment',
            'target_module_name'  => 'comments',
            'views'               => ['detail'],
            'available_on_create' => false,
            'allowed_actions'     => ['create', 'refresh'],
        ];
        $extensionTabs[] = [
            'id'                  => 'related_calendar',
            'label'               => 'Calendar',
            'category'            => 'app',
            'icon'                => 'bi bi-calendar-event',
            'partial'             => 'engine/partials/related_calendar_tab.twig',
            'has_add'             => true,
            'add_title'           => 'add_event',
            'target_module_name'  => 'calendar',
            'views'               => ['detail'],
            'available_on_create' => false,
            'allowed_actions'     => ['create', 'refresh'],
        ];
        $extensionTabs[] = [
            'id'                  => 'related_work_time',
            'label'               => 'Work Time',
            'category'            => 'app',
            'icon'                => 'bi bi-stopwatch',
            'partial'             => 'engine/partials/related_work_time_tab.twig',
            'has_add'             => true,
            'add_title'           => 'add_work_time',
            'target_module_name'  => 'work_time',
            'views'               => ['detail'],
            'available_on_create' => false,
            'allowed_actions'     => ['create', 'refresh'],
        ];
    }

    /**
     * Ensures timeline tab is present for CRUD and supported configuration modules.
     *
     * @param array<int, array<string, mixed>> &$extensionTabs
     */
    private function ensureTimelineTab(array &$extensionTabs, string $name, string $type): void
    {
        foreach ($extensionTabs as $tab) {
            if (($tab['id'] ?? '') === 'timeline') {
                return;
            }
        }

        if ($type === 'crud' || ModuleMetadata::matchesBootstrapCapability($name, 'audit_timeline')) {
            $extensionTabs[] = [
                'id'                  => 'timeline',
                'label'               => 'Timeline',
                'category'            => 'app',
                'icon'                => 'bi bi-clock-history',
                'partial'             => 'engine/partials/timeline_manager.twig',
                'has_add'             => false,
                'add_title'           => '',
                'views'               => ['detail'],
                'available_on_create' => false,
                'limit'               => 20,
            ];
        }
    }
}
