<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Trait providing semantic capability and feature introspection for system modules.
 *
 * Resolves runtime capabilities from `*_core_module_records` JSON columns (`assets_json`,
 * `geocoding_config_json`) with a pre-DB declarative fallback to `config/engine/bootstrap_modules.php`.
 *
 * @package App\Core\Engine\Domain\Model\Support
 */
trait ModuleFeaturesTrait
{
    public static function resetMemoryState(): void
    {
        self::bootstrapStore(true);
    }

    /** @return array<string, mixed> */
    private static function loadBootstrapConfig(): array
    {
        return self::bootstrapStore(false);
    }

    /** @return array<string, mixed> */
    private static function bootstrapStore(bool $reset): array
    {
        /** @var array<string, mixed>|null $cache */
        static $cache = null;
        if ($reset) {
            $cache = null;

            return [];
        }
        if ($cache !== null) {
            return $cache;
        }
        $cfgFile = dirname(__DIR__, 6) . '/config/engine/bootstrap_modules.php';
        $loaded = is_file($cfgFile) ? require $cfgFile : [];

        return is_array($loaded) ? $loaded : [];
    }

    public static function matchesBootstrapCapability(string $moduleName, string $capability): bool
    {
        $clean = strtolower(trim($moduleName));
        if (str_contains($clean, '.')) {
            $clean = substr($clean, (int) strpos($clean, '.') + 1);
        }
        $caps = self::loadBootstrapConfig()['module_capabilities'] ?? [];
        $list = is_array($caps) ? ($caps[$capability] ?? []) : [];

        return is_array($list) && in_array($clean, $list, true);
    }

    public static function isBootstrapConfigurationModule(string $moduleName): bool
    {
        $clean = str_replace('-', '_', strtolower(trim($moduleName)));
        if (str_contains($clean, '.')) {
            $clean = substr($clean, (int) strpos($clean, '.') + 1);
        }
        $list = self::loadBootstrapConfig()['configuration_modules'] ?? [];

        return is_array($list) && in_array($clean, $list, true);
    }

    public function hasModuleCapability(string $capability): bool
    {
        $bag = $this->assets;
        if (isset($bag['capabilities']) && is_array($bag['capabilities'])) {
            return in_array($capability, $bag['capabilities'], true);
        }
        $flagKey = 'capability_' . $capability;
        if (array_key_exists($flagKey, $bag)) {
            return !empty($bag[$flagKey]);
        }

        return self::matchesBootstrapCapability($this->name, $capability);
    }

    public function isIdentityModule(): bool
    {
        return isset($this->assets['tier_modules']) || $this->hasModuleCapability('identity');
    }

    public function supportsGeocoding(): bool
    {
        if ($this->geocodingConfig !== []) {
            return (bool) ($this->geocodingConfig['enabled'] ?? true);
        }
        $geoModules = self::loadBootstrapConfig()['geocoding_modules'] ?? [];

        return is_array($geoModules) && in_array($this->name, $geoModules, true);
    }

    public function supportsBulkMap(): bool
    {
        if (array_key_exists('supports_bulk_map', $this->geocodingConfig)) {
            return !empty($this->geocodingConfig['supports_bulk_map']);
        }

        return self::matchesBootstrapCapability($this->name, 'bulk_map');
    }

    public function supportsBulkTrip(): bool
    {
        if (array_key_exists('supports_bulk_trip', $this->geocodingConfig)) {
            return !empty($this->geocodingConfig['supports_bulk_trip']);
        }

        return self::matchesBootstrapCapability($this->name, 'bulk_trip');
    }

    /** @return list<string> */
    public function getAssetList(string $key): array
    {
        $bag = $this->resolveEffectiveAssetBag();
        $raw = $bag[$key] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, static fn(mixed $v): bool => is_string($v) && $v !== ''));
    }

    public function getAssetFlag(string $key): bool
    {
        $bag = $this->resolveEffectiveAssetBag();

        return !empty($bag[$key]);
    }

    public function getAssetString(string $key, string $default = ''): string
    {
        $bag = $this->resolveEffectiveAssetBag();
        $val = $bag[$key] ?? null;

        return is_string($val) && trim($val) !== '' ? trim($val) : $default;
    }

    /** @return array<string, mixed> */
    public function getAssetMap(string $key): array
    {
        $bag = $this->resolveEffectiveAssetBag();
        $raw = $bag[$key] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $map = [];
        foreach ($raw as $k => $v) {
            if (is_string($k)) {
                $map[$k] = $v;
            }
        }

        return $map;
    }

    public function supportsCards(): bool
    {
        return $this->hasCards
            || !empty($this->assets['has_cards'])
            || $this->cardsConfig !== [];
    }

    /** @return array<string, mixed> */
    public function resolveCardsConfig(): array
    {
        return $this->cardsConfig !== [] ? $this->cardsConfig : $this->getAssetMap('cards_config');
    }

    /** @return array<string, mixed> */
    private function resolveEffectiveAssetBag(): array
    {
        $all = self::loadBootstrapConfig()['module_assets'] ?? [];
        $fallback = is_array($all) && is_array($all[$this->name] ?? null) ? $all[$this->name] : [];

        return $this->assets !== [] ? array_replace($fallback, $this->assets) : $fallback;
    }

    public function getGeocodingFlag(string $key): bool
    {
        return !empty($this->geocodingConfig[$key]);
    }

    public function getBuilderUrlPrefix(): string
    {
        return $this->getAssetString('builder_url_prefix');
    }

    public function isPdfTemplateModule(): bool
    {
        $kind = $this->getAssetString('template_engine_kind');

        return $kind === 'pdf' || str_contains($this->getBuilderUrlPrefix(), '/pdf/');
    }

    public function getWizardEditClass(): string
    {
        return $this->getAssetString('wizard_edit_class');
    }

    public function getWizardEditLabel(): string
    {
        return $this->getAssetString('wizard_edit_label');
    }

    public function getConfigurationParam(): string
    {
        return $this->getAssetString('configuration_param');
    }

    public function supportsInstanceBanner(): bool
    {
        return $this->getAssetFlag('supports_instance_banner');
    }

    public function supportsTranslationsWidget(): bool
    {
        return $this->getAssetFlag('supports_translations_widget');
    }

    public function supportsCronActivity(): bool
    {
        return $this->getAssetFlag('supports_cron_activity') || $this->hasModuleCapability('cron_scheduler');
    }

    public function getDefaultSectionsLayout(): string
    {
        return $this->getAssetString('default_sections_layout', $this->isCalendarModule() ? 'accordion' : 'tabs');
    }

    public function supportsSandboxedEmailPreview(): bool
    {
        return $this->getAssetFlag('supports_email_preview');
    }

    public function supportsKnowledgeBasePublish(): bool
    {
        return $this->getAssetFlag('supports_kb_publish');
    }

    public function supportsEmailThread(): bool
    {
        return $this->hasEmailThread || $this->hasModuleCapability('email_thread');
    }

    public static function resolveEmailLinkColumn(string $moduleName): ?string
    {
        $clean = strtolower(trim($moduleName));
        if (str_contains($clean, '.')) {
            $clean = substr($clean, (int) strpos($clean, '.') + 1);
        }
        $map = self::loadBootstrapConfig()['email_link_columns'] ?? [];

        return is_array($map) && isset($map[$clean]) && is_string($map[$clean]) ? $map[$clean] : null;
    }

    public function isCalendarModule(): bool
    {
        return !empty($this->calendarConfig['supports_invite']) || $this->hasModuleCapability('calendar_events');
    }

    public function isContactModule(): bool
    {
        return $this->hasModuleCapability('contact_person');
    }

    public function isFieldDefinitionModule(): bool
    {
        return ($this->assets['wizard_edit_class'] ?? null) === 'btn-edit-field-wizard'
            || $this->hasModuleCapability('field_definition');
    }

    public function isModuleCatalog(): bool
    {
        return ($this->assets['wizard_edit_class'] ?? null) === 'btn-edit-module-wizard'
            || $this->hasModuleCapability('module_catalog');
    }

    public function isIntegrationModule(): bool
    {
        return $this->hasModuleCapability('integration_connector');
    }

    public function isStructureModule(): bool
    {
        return !empty($this->assets['supports_hierarchy_modal']) || $this->hasModuleCapability('structure_hierarchy');
    }

    public function isAccessModule(): bool
    {
        return $this->workspacePartial === 'engine/partials/access_manager_board.twig'
            || $this->hasModuleCapability('access_control');
    }

    public function isMenuModule(): bool
    {
        return $this->workspacePartial === 'engine/partials/menu_manager_board.twig'
            || $this->hasModuleCapability('menu_navigation');
    }

    public function isProfileModule(): bool
    {
        return $this->workspacePartial === 'engine/partials/profiles_manager_board.twig'
            || $this->hasModuleCapability('profile_matrix');
    }

    public function isPicklistModule(): bool
    {
        return $this->workspacePartial === 'engine/partials/picklists_manager_board.twig'
            || $this->hasModuleCapability('picklist_dictionary');
    }

    public function isTagsModule(): bool
    {
        return $this->workspacePartial === 'engine/partials/tags_manager_board.twig'
            || $this->hasModuleCapability('tags_catalog');
    }

    public function isViewTemplatesCatalog(): bool
    {
        return $this->hasModuleCapability('exclusive_default_by_type');
    }

    public function supportsDocumentActions(): bool
    {
        return $this->getAssetFlag('supports_document_actions') || $this->hasModuleCapability('document_actions');
    }

    /** Checks whether direct record creation through Universal Engine endpoints is permitted. */
    public function supportsEngineCreate(): bool
    {
        return $this->type === 'crud' && !$this->getAssetFlag('disable_engine_create');
    }

    public function getDisplayTitleColumn(): string
    {
        return $this->isContactModule() ? 'first_name, last_name' : 'name';
    }

    /** Derives a clean ASCII snake_case code key from a human-readable label or title. */
    public static function slugifyCodeKey(string $rawText, int $maxLength = 64): string
    {
        $latinMap = [
            "\u{0105}" => 'a', "\u{0107}" => 'c', "\u{0119}" => 'e', "\u{0142}" => 'l', "\u{0144}" => 'n',
            "\u{00F3}" => 'o', "\u{015B}" => 's', "\u{017A}" => 'z', "\u{017C}" => 'z', "\u{0104}" => 'a',
            "\u{0106}" => 'c', "\u{0118}" => 'e', "\u{0141}" => 'l', "\u{0143}" => 'n', "\u{00D3}" => 'o',
            "\u{015A}" => 's', "\u{0179}" => 'z', "\u{017B}" => 'z',
        ];
        $mapped = strtr(trim($rawText), $latinMap);
        $ascii = function_exists('iconv') ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $mapped) : false;
        $base = strtolower($ascii !== false ? $ascii : $mapped);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', $base), '_');

        return $slug !== '' ? substr($slug, 0, max(8, $maxLength)) : 'custom_' . bin2hex(random_bytes(3));
    }
}
