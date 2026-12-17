<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;

/**
 * Field UI Configuration Helper.
 *
 * Resolves field icons, title field fallbacks, display modes, and date/time formatting
 * from explicit DB columns (`f.icon_class`, `u.icon_class`) and `config/engine/field_icons.php`.
 */
final class FieldUiConfiguration implements ResettableCacheInterface
{
    private const string ICON_ACTIVITY = 'bi bi-activity';
    private const string ICON_TAGS = 'bi bi-tags';

    /** @var array<string, mixed>|null */
    private static ?array $catalog = null;

    public static function resetMemoryState(): void
    {
        self::$catalog = null;
    }

    /**
     * Resolves icon class for field from explicit DB column, validation rule, key map, or UiType map.
     *
     * @param array<string, mixed> $validationRules
     */
    public function resolveIconClass(
        string $fieldKey,
        string $uitypeName,
        array $validationRules,
        ?string $fieldIconClass = null,
        ?string $uitypeIconClass = null
    ): string {
        $ruleIcon = isset($validationRules['icon_class']) && is_string($validationRules['icon_class'])
            ? trim($validationRules['icon_class'])
            : '';
        $explicit = trim((string) ($fieldIconClass ?? ''));
        if ($explicit !== '' || $ruleIcon !== '') {
            return $explicit !== '' ? $explicit : $ruleIcon;
        }

        $uitypeExplicit = trim((string) ($uitypeIconClass ?? ''));
        if ($uitypeExplicit !== '') {
            return $uitypeExplicit;
        }

        $uitypeIcons = $this->getMap('uitype_icons');

        return $this->resolveHeuristicIcon($fieldKey) ?? ($uitypeIcons[$uitypeName] ?? 'bi bi-tag');
    }

    /** @return list<string> */
    public function titleFieldKeys(): array
    {
        $cfg = self::loadCatalog();
        $raw = $cfg['title_field_keys'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, static fn(mixed $v): bool => is_string($v) && $v !== ''));
    }

    /**
     * Resolves form display mode.
     *
     * @param array<string, mixed> $validationRules Validation rules.
     */
    public function resolveFormDisplayMode(array $validationRules): string
    {
        if (isset($validationRules['form_display_mode']) && is_string($validationRules['form_display_mode'])) {
            return $validationRules['form_display_mode'];
        }

        if (isset($validationRules['display_mode']) && is_string($validationRules['display_mode'])) {
            return $validationRules['display_mode'];
        }

        return 'icon_label_value';
    }

    /**
     * Resolves date/time display format string.
     *
     * @param array<string, mixed> $validationRules Validation rules dictionary.
     */
    public function resolveDisplayFormat(string $uitypeName, array $validationRules): string
    {
        $custom = $validationRules['display_format'] ?? $validationRules['date_format'] ?? null;
        if (is_string($custom) && $custom !== '') {
            return $custom;
        }

        return ($uitypeName === 'date' || $uitypeName === 'date_picker') ? 'date_only' : 'datetime_seconds';
    }

    /** @return list<string> */
    public function parseAllowedModules(?string $relationModule): array
    {
        $raw = trim((string) ($relationModule ?? ''));
        if ($raw === '') {
            return [];
        }
        $decoded = (str_starts_with($raw, '[') && str_ends_with($raw, ']'))
            ? json_decode($raw, true)
            : explode(',', $raw);
        if (!is_array($decoded)) {
            return [];
        }
        $modules = [];
        foreach ($decoded as $item) {
            $slug = strtolower(trim((string) $item));
            if ($slug !== '' && preg_match('/^[a-z0-9_]{1,64}$/', $slug) === 1 && !in_array($slug, $modules, true)) {
                $modules[] = $slug;
            }
        }

        return $modules;
    }

    /** @return list<array{name: string, icon: string}> */
    public function resolveAllowedModuleCatalog(?string $relationModule): array
    {
        $allowed = $this->parseAllowedModules($relationModule);
        if ($allowed === []) {
            $allowed = ['companies', 'partners', 'contacts'];
        }
        $icons = [
            'companies' => 'bi bi-building', 'partners' => 'bi bi-people', 'suppliers' => 'bi bi-truck',
            'contacts' => 'bi bi-person-vcard', 'opportunities' => 'bi bi-bullseye',
            'contracts' => 'bi bi-file-earmark-check', 'projects' => 'bi bi-kanban',
            'campaigns' => 'bi bi-megaphone', 'tickets' => 'bi bi-ticket-detailed',
            'quotes' => 'bi bi-file-earmark-text', 'orders' => 'bi bi-cart-check',
            'invoices' => 'bi bi-receipt-cutoff', 'cost_invoices' => 'bi bi-receipt',
            'receipts' => 'bi bi-receipt', 'project_stages' => 'bi bi-diagram-3',
            'project_tasks' => 'bi bi-check2-square', 'tasks' => 'bi bi-check2-square',
            'products' => 'bi bi-box-seam', 'services' => 'bi bi-tools', 'digitals' => 'bi bi-cloud-check',
            'sold_items' => 'bi bi-hdd-rack', 'inquiries' => 'bi bi-question-circle',
            'deliveries' => 'bi bi-box2', 'shipments' => 'bi bi-send',
        ];

        return array_map(
            static fn(string $mod): array => ['name' => $mod, 'icon' => $icons[$mod] ?? 'bi bi-link-45deg'],
            $allowed
        );
    }

    private function resolveHeuristicIcon(string $fieldKey): ?string
    {
        $keyIcons = $this->getMap('field_key_icons');
        if (isset($keyIcons[$fieldKey])) {
            return $keyIcons[$fieldKey];
        }

        if (str_ends_with($fieldKey, '_status')) {
            return self::ICON_ACTIVITY;
        }

        return (str_ends_with($fieldKey, '_category') || str_contains($fieldKey, 'category'))
            ? self::ICON_TAGS
            : null;
    }

    /** @return array<string, string> */
    private function getMap(string $key): array
    {
        $cfg = self::loadCatalog();
        $raw = $cfg[$key] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $map = [];
        foreach ($raw as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $map[$k] = $v;
            }
        }

        return $map;
    }

    /** @return array<string, mixed> */
    private static function loadCatalog(): array
    {
        if (self::$catalog !== null) {
            return self::$catalog;
        }

        $file = dirname(__DIR__, 6) . '/config/engine/field_icons.php';
        $loaded = is_file($file) ? require $file : [];
        self::$catalog = is_array($loaded) ? $loaded : [];

        return self::$catalog;
    }
}
