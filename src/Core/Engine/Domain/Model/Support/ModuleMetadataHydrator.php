<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Module Metadata Hydrator.
 *
 * Hydrates immutable ModuleMetadata value objects from raw database row arrays.
 *
 * @package App\Core\Engine\Domain\Model\Support
 */
final readonly class ModuleMetadataHydrator
{
    private ModuleExtensionTabCatalog $tabCatalog;

    /**
     * ModuleMetadataHydrator constructor.
     *
     * @param ModuleExtensionTabCatalog|null $tabCatalog Extension tab catalog helper.
     */
    public function __construct(
        ?ModuleExtensionTabCatalog $tabCatalog = null,
    ) {
        $this->tabCatalog = $tabCatalog ?? new ModuleExtensionTabCatalog();
    }

    /**
     * Creates a ModuleMetadata instance from a raw database row array.
     *
     * @param array<string, mixed> $row Raw database row.
     * @return ModuleMetadata Hydrated ModuleMetadata value object.
     */
    public function hydrateFromRow(array $row): ModuleMetadata
    {
        $iconClass = isset($row['icon_class']) && (string) $row['icon_class'] !== ''
            ? (string) $row['icon_class']
            : ModuleMetadata::DEFAULT_ICON;
        $name = (string) $row['name'];
        $type = (string) $row['type'];
        $hasLineItems = $this->resolveBool($row, 'has_line_items');
        $isPanelManaged = $this->resolveIsPanelManaged($row);
        $kanbanField = (string) ($row['kanban_field_name'] ?? '');
        $assets = $this->decodeJsonMap($row['assets_json'] ?? ($row['assets'] ?? null));
        $workspacePartial = trim((string) ($row['workspace_partial'] ?? ''));

        return new ModuleMetadata(
            id:                     (int) $row['id'],
            type:                   $type,
            name:                   $name,
            label:                  (string) ($row['label'] ?? ''),
            routeUrl:               (string) ($row['route_url'] ?? ''),
            apiEndpoint:            (string) ($row['api_endpoint'] ?? ''),
            iconClass:              $iconClass,
            version:                (string) ($row['version'] ?? '1.0.0'),
            isActive:               $this->resolveBool($row, 'is_active', true),
            description:            (string) ($row['description'] ?? ''),
            tableName:              $this->assertOptionalIdentifier($row['table_name'] ?? ''),
            tableAlias:             $this->assertOptionalIdentifier($row['table_alias'] ?? ''),
            primaryKey:             $this->assertOptionalIdentifier($row['primary_key'] ?? 'id'),
            hasList:                $this->resolveBool($row, 'has_list', true),
            hasGrid:                $this->resolveBool($row, 'has_grid', true),
            hasCalendar:            $this->resolveBool($row, 'has_calendar'),
            hasKanban:              $this->resolveBool($row, 'has_kanban'),
            kanbanFieldName:        $kanbanField !== '' ? $kanbanField : null,
            hasGantt:               $this->resolveBool($row, 'has_gantt'),
            hasLineItems:           $hasLineItems,
            hasTree:                $this->resolveBool($row, 'has_tree'),
            defaultView:            (string) ($row['default_view'] ?? 'list'),
            defaultCreateMode:      (string) ($row['default_create_mode'] ?? 'standard'),
            createPresentationMode: (string) ($row['create_presentation_mode'] ?? 'page'),
            extensionTabs:          $this->resolveExtensionTabs($name, $type, $hasLineItems, $row),
            allowedHosts:           $this->resolveAllowedHosts(
                $row['allowed_hosts'] ?? null,
                $row['tier_id'] ?? null
            ),
            tier:                   (string) ($row['tier'] ?? 'panel'),
            isPanelManaged:         $isPanelManaged,
            tierModules:            $this->resolveTierModules(
                $name,
                $isPanelManaged,
                $row['tier_modules'] ?? ($assets['tier_modules'] ?? null)
            ),
            isControlPlaneOnly:     $this->resolveBool($row, 'is_control_plane_only'),
            isConfiguration:        $this->resolveBool(
                $row,
                'is_configuration',
                ModuleMetadata::isBootstrapConfigurationModule($name)
            ),
            hasNestedSet:           $this->resolveBool($row, 'has_nested_set'),
            hasEmailThread:         $this->resolveBool($row, 'has_email_thread'),
            workspacePartial:       $workspacePartial !== '' ? $workspacePartial : null,
            assets:                 $assets,
            calendarConfig:         $this->decodeJsonMap($row['calendar_config_json'] ?? null),
            kanbanConfig:           $this->decodeJsonMap($row['kanban_config_json'] ?? null),
            geocodingConfig:        $this->decodeJsonMap($row['geocoding_config_json'] ?? null),
            routeAliases:           $this->decodeStringList($row['route_aliases_json'] ?? null),
            hasCards:               $this->resolveHasCards($row, $name, $assets),
            cardsConfig:            $this->decodeJsonMap($row['cards_config_json'] ?? null),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $assets
     */
    private function resolveHasCards(array $row, string $name, array $assets): bool
    {
        if (array_key_exists('has_cards', $row)) {
            return (bool) $row['has_cards'];
        }

        return !empty($assets['has_cards']) || ModuleMetadata::matchesBootstrapCapability($name, 'cards_view');
    }

    /** @param array<string, mixed> $row */
    private function resolveBool(array $row, string $key, bool $default = false): bool
    {
        return isset($row[$key]) ? (bool) $row[$key] : $default;
    }

    private function assertOptionalIdentifier(mixed $raw): string
    {
        $val = (string) $raw;

        return $val !== '' ? SqlIdentifierValidator::assertIdentifier($val) : '';
    }

    /** @param array<string, mixed> $row */
    private function resolveIsPanelManaged(array $row): bool
    {
        if (isset($row['is_panel_managed'])) {
            return (bool) $row['is_panel_managed'];
        }

        return in_array(
            (string) ($row['management_type'] ?? ''),
            ['multi_tier_manageable', 'multi_tier_unmanageable'],
            true
        );
    }

    /**
     * Resolves per-tier module mapping from explicit configuration or panel-managed metadata.
     *
     * @param string $name           Module machine name.
     * @param bool   $isPanelManaged Whether the module is managed across tiers by Panel.
     * @param mixed  $rawTierModules Optional explicit tier_modules array or JSON string.
     * @return array<string, string> Mapping of tier code => target module key.
     */
    public function resolveTierModules(
        string $name,
        bool $isPanelManaged,
        mixed $rawTierModules = null
    ): array {
        $explicit = $this->parseExplicitTierModules($rawTierModules);
        if ($explicit !== []) {
            return $explicit;
        }

        if (!$isPanelManaged) {
            return [];
        }
        $map = [];
        foreach (TierRegistry::names() as $tierName) {
            $map[$tierName] = $name;
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<int, array<string, mixed>>
     */
    private function resolveExtensionTabs(string $name, string $type, bool $hasLineItems, array $row): array
    {
        $defaults = $this->tabCatalog->resolveTabs($name, $type, $hasLineItems);
        $rawCustom = $row['extension_tabs'] ?? $row['extension_tabs_json'] ?? null;
        $decoded = null;
        if (is_string($rawCustom) && trim($rawCustom) !== '') {
            $decoded = json_decode($rawCustom, true);
        } elseif (is_array($rawCustom)) {
            $decoded = $rawCustom;
        }
        if (!is_array($decoded) || $decoded === []) {
            return $defaults;
        }

        $timelineTab = null;
        $byId = [];
        foreach ([...$defaults, ...$decoded] as $item) {
            if (!is_array($item) || empty($item['id']) || !is_string($item['id'])) {
                continue;
            }
            if ($item['id'] === 'timeline') {
                $timelineTab = $item;
            } else {
                $byId[$item['id']] = $item;
            }
        }
        $merged = array_values($byId);
        if ($timelineTab !== null) {
            $merged[] = $timelineTab;
        }

        return $merged;
    }

    /** @return array<string, string> */
    private function parseExplicitTierModules(mixed $rawTierModules): array
    {
        $parsed = $this->decodeJsonMap($rawTierModules);
        if ($parsed === []) {
            return [];
        }

        $normalized = [];
        foreach ($parsed as $tierKey => $moduleKey) {
            if (is_string($moduleKey) && $tierKey !== '' && $moduleKey !== '') {
                $normalized[strtolower(trim($tierKey))] = trim($moduleKey);
            }
        }

        return $normalized;
    }

    /** @return array<string, mixed> */
    private function decodeJsonMap(mixed $raw): array
    {
        $parsed = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;
        if (!is_array($parsed)) {
            return [];
        }

        $map = [];
        foreach ($parsed as $k => $v) {
            if (is_string($k)) {
                $map[$k] = $v;
            }
        }

        return $map;
    }

    /** @return list<string> */
    private function decodeStringList(mixed $raw): array
    {
        $parsed = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;
        if (!is_array($parsed)) {
            return [];
        }

        return array_values(array_filter($parsed, static fn(mixed $v): bool => is_string($v) && $v !== ''));
    }

    /**
     * Resolves allowed hosts array from raw value.
     *
     * @param mixed $rawHosts Raw allowed hosts payload.
     * @return list<int|string> Allowed hosts array.
     */
    public function resolveAllowedHosts(mixed $rawHosts, mixed $rawTierId = null): array
    {
        if (is_array($rawHosts)) {
            return array_values($rawHosts);
        }

        if (is_string($rawHosts) && $rawHosts !== '') {
            $decoded = json_decode($rawHosts, true);
            if (is_array($decoded)) {
                return array_values($decoded);
            }
        }

        $tierId = is_numeric($rawTierId) ? (int) $rawTierId : 1;

        return [$tierId > 1 ? $tierId : 1];
    }
}
