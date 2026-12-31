<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\RecordView\Domain\Service\RecordViewLabelCatalog;

/**
 * Immutable Value Object representing a single-record view definition.
 *
 * @package App\Core\RecordView\Domain\Model
 */
final readonly class RecordViewDefinition
{
    public const string KIND_PRESET = 'preset';
    public const string KIND_CUSTOM = 'custom';
    private const string DEFAULT_ICON = 'bi bi-columns-gap';

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        public int $id,
        public string $viewCode,
        public string $targetModule,
        public string $slug,
        public string $label,
        public string $iconClass = self::DEFAULT_ICON,
        public string $viewKind = self::KIND_PRESET,
        public ?string $providerKey = null,
        public ?string $templatePath = null,
        public ?string $requiredAction = null,
        public array $config = [],
        public ?string $visibilityConditions = null,
        public bool $isDefault = false,
        public int $sortOrder = 10,
        public string $viewAccess = 'authenticated',
        public ?string $allowedProfileIds = null,
        public ?string $allowedAccessIds = null,
    ) {
    }

    /**
     * Hydrates a domain definition from a database record array.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $decodedConfig = self::decodeConfigJson($row['config_json'] ?? null);
        $rawKind = strtolower(trim((string) ($row['view_kind'] ?? self::KIND_PRESET)));
        $kind = $rawKind === self::KIND_CUSTOM ? self::KIND_CUSTOM : self::KIND_PRESET;
        $icon = self::sanitizeIconClass((string) ($row['icon_class'] ?? self::DEFAULT_ICON));

        return new self(
            id: (int) ($row['id'] ?? 0),
            viewCode: (string) ($row['view_code'] ?? ''),
            targetModule: strtolower(trim((string) ($row['target_module'] ?? ''))),
            slug: self::sanitizeSlug((string) ($row['slug'] ?? 'default')),
            label: (string) ($row['label'] ?? 'Default'),
            iconClass: $icon,
            viewKind: $kind,
            providerKey: self::nullableTrimmed($row['provider_key'] ?? null),
            templatePath: self::nullableTrimmed($row['template_path'] ?? null),
            requiredAction: self::nullableTrimmed($row['required_action'] ?? null),
            config: $decodedConfig,
            visibilityConditions: self::nullableTrimmed($row['visibility_conditions'] ?? null),
            isDefault: (int) ($row['is_default'] ?? 0) === 1,
            sortOrder: (int) ($row['sort_order'] ?? 10),
            viewAccess: self::nullableTrimmed($row['view_access'] ?? null) ?? 'authenticated',
            allowedProfileIds: self::nullableTrimmed($row['allowed_profile_ids'] ?? null),
            allowedAccessIds: self::nullableTrimmed($row['allowed_access_ids'] ?? null),
        );
    }

    /**
     * Creates the implicit fallback view when a module has no explicit custom definitions.
     */
    public static function createDefaultFallback(string $moduleName): self
    {
        $mod = strtolower(trim($moduleName));
        [$label, $icon] = RecordViewLabelCatalog::resolveRecordView($mod, false);

        return new self(
            id: 0,
            viewCode: strtoupper($mod) . '_DEFAULT',
            targetModule: $mod,
            slug: 'default',
            label: $label,
            iconClass: $icon,
            viewKind: self::KIND_PRESET,
            isDefault: true,
            sortOrder: 10,
        );
    }

    /**
     * Creates the implicit dynamic 360° workspace view for modules without explicit DB rows.
     */
    public static function createDefault360Workspace(string $moduleName): self
    {
        $mod = strtolower(trim($moduleName));
        [$label, $icon] = RecordViewLabelCatalog::resolveRecordView($mod, true);

        return new self(
            id: 0,
            viewCode: strtoupper($mod) . '_360_DEFAULT',
            targetModule: $mod,
            slug: 'summary_360',
            label: $label,
            iconClass: $icon,
            viewKind: self::KIND_CUSTOM,
            providerKey: 'record_360_workspace',
            isDefault: true,
            sortOrder: 5,
        );
    }

    public function isCustomWorkspace(): bool
    {
        return $this->viewKind === self::KIND_CUSTOM && $this->providerKey !== null;
    }

    /**
     * @return list<string>|null Null when all sections remain visible.
     */
    public function getVisibleSections(): ?array
    {
        $raw = $this->config['visible_sections'] ?? null;
        if (!is_array($raw) || $raw === []) {
            return null;
        }

        $items = array_values(array_filter(
            array_map(static fn(mixed $val): string => strtolower(trim((string) $val)), $raw),
            static fn(string $val): bool => $val !== ''
        ));

        return $items !== [] ? $items : null;
    }

    /**
     * @return list<string>|null Null when all relation/extension tabs remain visible.
     */
    public function getVisibleRelations(): ?array
    {
        $raw = $this->config['visible_relations'] ?? $this->config['visible_relation_keys'] ?? null;
        if (!is_array($raw) || $raw === []) {
            return null;
        }

        $items = array_values(array_filter(
            array_map(static fn(mixed $val): string => strtolower(trim((string) $val)), $raw),
            static fn(string $val): bool => $val !== ''
        ));

        return $items !== [] ? $items : null;
    }

    /**
     * @return list<string>
     */
    public function getHiddenWidgets(): array
    {
        $raw = $this->config['hidden_widgets'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn(mixed $val): string => trim((string) $val), $raw),
            static fn(string $val): bool => $val !== ''
        ));
    }

    /**
     * @return array<string, array{x: int, y: int, w: int, h: int}>
     */
    public function getLayoutOverrides(): array
    {
        $raw = $this->config['layout'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $layout = [];
        foreach ($raw as $widgetId => $coords) {
            if (!is_string($widgetId) || !is_array($coords)) {
                continue;
            }
            $layout[$widgetId] = [
                'x' => max(0, (int) ($coords['x'] ?? 0)),
                'y' => max(0, (int) ($coords['y'] ?? 0)),
                'w' => max(1, min(12, (int) ($coords['w'] ?? 6))),
                'h' => max(2, min(24, (int) ($coords['h'] ?? 12))),
            ];
        }

        return $layout;
    }

    public function getHideTabHeadersOverride(): ?bool
    {
        return array_key_exists('hide_tab_headers', $this->config)
            ? (bool) $this->config['hide_tab_headers']
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSwitcherItem(bool $isActive): array
    {
        return [
            'id'           => $this->id,
            'slug'         => $this->slug,
            'label'        => $this->label,
            'icon_class'   => $this->iconClass,
            'view_kind'    => $this->viewKind,
            'provider_key' => $this->providerKey,
            'is_r360'      => $this->providerKey === 'record_360_workspace',
            'is_default'   => $this->isDefault,
            'is_active'    => $isActive,
        ];
    }

    public static function sanitizeSlug(string $raw): string
    {
        $clean = strtolower(trim($raw));

        return preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/', $clean) === 1 ? $clean : 'default';
    }

    private static function sanitizeIconClass(string $raw): string
    {
        $clean = trim($raw);

        return preg_match('/^[a-z0-9\s\-_]{1,64}$/i', $clean) === 1 ? $clean : self::DEFAULT_ICON;
    }

    private static function nullableTrimmed(mixed $val): ?string
    {
        if (!is_string($val)) {
            return null;
        }
        $trimmed = trim($val);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeConfigJson(mixed $rawConfig): array
    {
        if (is_array($rawConfig)) {
            return $rawConfig;
        }
        if (!is_string($rawConfig) || trim($rawConfig) === '') {
            return [];
        }
        $decoded = json_decode($rawConfig, true);

        return is_array($decoded) ? $decoded : [];
    }
}
