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
 * module capabilities (`inventory_lines`, `related_activities`, `audit_timeline`) normalized via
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
     * @param bool   $hasInventory Whether inventory items are supported.
     * @return array<int, array<string, mixed>> Extension tabs list.
     */
    public function resolveTabs(string $name, string $type, bool $hasInventory = false): array
    {
        $extensionTabs = [];

        if ($hasInventory || ModuleMetadata::matchesBootstrapCapability($name, 'inventory_lines')) {
            $extensionTabs[] = [
                'id'                  => 'inventory_items',
                'label'               => 'Items',
                'category'            => 'app',
                'icon'                => 'bi bi-table',
                'partial'             => 'engine/partials/inventory_table_tab.twig',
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
            'App\\Modules\\Admin\\Administrator\\Domain\\Extension\\AdministratorExtensionTabProvider',
            'App\\Modules\\Pdf\\Domain\\Extension\\PdfExtensionTabProvider',
            'App\\Modules\\Projects\\Domain\\Extension\\ProjectsExtensionTabProvider',
            'App\\Modules\\Documents\\Domain\\Extension\\DocumentsExtensionTabProvider',
            'App\\Modules\\Structure\\Domain\\Extension\\StructureExtensionTabProvider',
            'App\\Modules\\User\\Domain\\Extension\\UserExtensionTabProvider',
            'App\\Modules\\User\\Inquiries\\Domain\\Extension\\InquiriesExtensionTabProvider',
            'App\\Modules\\Mail\\Domain\\Extension\\MailExtensionTabProvider',
            'App\\Modules\\Admin\\SyncProfiles\\Domain\\Extension\\SyncProfileExtensionTabProvider',
            'App\\Modules\\Admin\\LayoutWidgets\\Domain\\Extension\\CmsStudioExtensionTabProvider',
            'App\\Core\\Sync\\Domain\\Extension\\RecordSyncAuditExtensionTabProvider',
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
