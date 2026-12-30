<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Plugin\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable declarative descriptor of an independent UI / CMS page plugin (`Config/plugin.php`).
 *
 * Pure Domain value object with zero framework, database, or outer-layer dependencies.
 */
final readonly class PluginManifest
{
    public const string ORIGIN_CORE = 'core';
    public const string ORIGIN_EXTENSION = 'extension';
    public const string ORIGIN_CUSTOM = 'custom';

    public const string ARCHETYPE_HTML = 'html_content';
    public const string ARCHETYPE_STRUCTURED = 'structured_visual';
    public const string ARCHETYPE_DYNAMIC = 'dynamic_config';
    public const string ARCHETYPE_SYSTEM = 'system_fixed';

    /**
     * @param list<string>                                                             $profiles
     * @param list<string>                                                             $shortcodeAliases
     * @param list<string>                                                             $classAliases
     * @param list<string>                                                             $variants
     * @param array{mode: string, ttl: int, vary_by: list<string>, tags: list<string>} $cachePolicy
     * @param array<string, array<string, mixed>>                                      $parameters
     * @param array{styles: list<string>, scripts: list<string>, dependencies: list<string>} $assets
     * @param list<string>                                                             $overlayDirs
     */
    public function __construct(
        public string $key,
        public string $origin,
        public string $version,
        public array $profiles,
        public string $group,
        public string $pluginType,
        public string $editorArchetype,
        public string $label,
        public string $summary,
        public string $icon,
        public string $blockClass,
        public ?string $paramsDtoClass = null,
        public bool $shortcodeEnabled = false,
        public array $shortcodeAliases = [],
        public array $classAliases = [],
        public array $variants = ['default'],
        public string $defaultChrome = 'inherited',
        public array $cachePolicy = ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
        public array $parameters = [],
        public array $assets = ['styles' => [], 'scripts' => [], 'dependencies' => []],
        public string $sourceUrl = '',
        public string $sourceLabel = '',
        public string $sourceDir = '',
        public array $overlayDirs = [],
    ) {
    }

    public function isCoreOrigin(): bool
    {
        return $this->origin === self::ORIGIN_CORE;
    }

    /**
     * Returns all active inline shortcode tags (`{{ plugin:<tag> }}`) when shortcode rendering is enabled.
     *
     * @return list<string>
     */
    public function allShortcodeTags(): array
    {
        if (!$this->shortcodeEnabled) {
            return [];
        }

        return self::uniqueStrings([$this->key, ...$this->shortcodeAliases], true);
    }

    /**
     * Returns all FQCN and short-class identifiers resolving to this plugin (zero `Legacy*` classes needed).
     *
     * @return list<string>
     */
    public function allClassIdentifiers(): array
    {
        $candidates = [$this->blockClass, self::shortClassName($this->blockClass)];
        foreach ($this->classAliases as $alias) {
            $trimmed = trim($alias);
            if ($trimmed !== '') {
                $candidates[] = $trimmed;
                $candidates[] = self::shortClassName($trimmed);
            }
        }

        return self::uniqueStrings($candidates, false);
    }

    /**
     * Returns all ordered directories contributing resources/assets (`sourceDir` followed by `overlayDirs`).
     *
     * @return list<string>
     */
    public function allPackageDirs(): array
    {
        $dirs = $this->sourceDir !== '' ? [$this->sourceDir] : [];
        foreach ($this->overlayDirs as $dir) {
            if ($dir !== '' && !in_array($dir, $dirs, true)) {
                $dirs[] = $dir;
            }
        }

        return $dirs;
    }

    /**
     * Applies an additive `Config/plugin.extend.php` overlay without replacing the canonical plugin identity.
     *
     * @param array<string, mixed> $overlay
     */
    public function withOverlay(array $overlay, string $overlayDir = ''): self
    {
        return new self(
            key: $this->key,
            origin: $this->origin,
            version: self::pickNonEmptyString($overlay, 'version', $this->version),
            profiles: self::mergeStringField($this->profiles, $overlay, 'profiles', true),
            group: $this->group,
            pluginType: $this->pluginType,
            editorArchetype: $this->editorArchetype,
            label: self::pickNonEmptyString($overlay, 'label', $this->label),
            summary: self::pickNonEmptyString($overlay, 'summary', $this->summary),
            icon: self::pickNonEmptyString($overlay, 'icon', $this->icon),
            blockClass: self::pickNonEmptyString($overlay, 'block_class', $this->blockClass),
            paramsDtoClass: self::pickNullableString($overlay, 'params_dto', $this->paramsDtoClass),
            shortcodeEnabled: $this->resolveOverlayShortcodeEnabled($overlay),
            shortcodeAliases: $this->mergeOverlayShortcodeAliases($overlay),
            classAliases: self::mergeStringField($this->classAliases, $overlay, 'class_aliases', false),
            variants: self::mergeStringField($this->variants, $overlay, 'variants', true),
            defaultChrome: self::pickNonEmptyString($overlay, 'default_chrome', $this->defaultChrome),
            cachePolicy: $this->mergeOverlayCache($overlay['cache'] ?? null),
            parameters: $this->mergeOverlayParameters($overlay['parameters'] ?? null),
            assets: $this->mergeOverlayAssets($overlay['assets'] ?? null),
            sourceUrl: is_string($overlay['source_url'] ?? null) ? $overlay['source_url'] : $this->sourceUrl,
            sourceLabel: is_string($overlay['source_label'] ?? null) ? $overlay['source_label'] : $this->sourceLabel,
            sourceDir: $this->sourceDir,
            overlayDirs: $this->appendOverlayDir($overlayDir),
        );
    }

    /**
     * Converts this manifest into the visual editor archetype descriptor consumed by `#1081 Plugin Studio`.
     *
     * @return array<string, mixed>
     */
    public function toStudioDescriptor(): array
    {
        [$badgeLabel, $badgeTone] = match ($this->editorArchetype) {
            self::ARCHETYPE_HTML       => ['Editable HTML', 'primary'],
            self::ARCHETYPE_STRUCTURED => ['Visual Block', 'info'],
            self::ARCHETYPE_DYNAMIC    => ['Dynamic Module', 'success'],
            default                    => ['System Plugin', 'secondary'],
        };
        $hasSchemaKind = $this->editorArchetype === self::ARCHETYPE_STRUCTURED
            || $this->editorArchetype === self::ARCHETYPE_HTML;

        return [
            'editor_mode'         => $this->editorArchetype,
            'widget_type'         => $this->key,
            'badge_label'         => $badgeLabel,
            'badge_tone'          => $badgeTone,
            'icon'                => $this->icon,
            'summary'             => $this->summary !== '' ? $this->summary : $this->label,
            'schema_kind'         => $hasSchemaKind ? $this->key : '',
            'source_url'          => $this->sourceUrl,
            'source_label'        => $this->sourceLabel,
            'supported_variants'  => $this->variants,
            'config_fields'       => array_keys($this->parameters),
            'parameter_schema'    => $this->parameters,
            'supports_html'       => $this->editorArchetype === self::ARCHETYPE_HTML,
            'supports_structured' => $this->editorArchetype === self::ARCHETYPE_STRUCTURED,
        ];
    }

    /** @param array<string, mixed> $overlay */
    private function resolveOverlayShortcodeEnabled(array $overlay): bool
    {
        if (is_bool($overlay['shortcode_enabled'] ?? null)) {
            return $overlay['shortcode_enabled'];
        }
        $shortcodeBlock = is_array($overlay['shortcode'] ?? null) ? $overlay['shortcode'] : [];

        return is_bool($shortcodeBlock['enabled'] ?? null) ? $shortcodeBlock['enabled'] : $this->shortcodeEnabled;
    }

    /** @return list<string> */
    private function appendOverlayDir(string $overlayDir): array
    {
        if ($overlayDir === '' || in_array($overlayDir, $this->overlayDirs, true)) {
            return $this->overlayDirs;
        }

        return [...$this->overlayDirs, $overlayDir];
    }

    /**
     * @param list<string>         $base
     * @param array<string, mixed> $overlay
     * @return list<string>
     */
    private static function mergeStringField(array $base, array $overlay, string $key, bool $lower): array
    {
        if (!isset($overlay[$key]) || !is_array($overlay[$key])) {
            return $base;
        }

        return self::uniqueStrings([...$base, ...self::extractStringList($overlay[$key])], $lower);
    }

    /** @param array<string, mixed> $overlay */
    private static function pickNonEmptyString(array $overlay, string $key, string $fallback): string
    {
        $val = $overlay[$key] ?? null;

        return is_string($val) && trim($val) !== '' ? trim($val) : $fallback;
    }

    /** @param array<string, mixed> $overlay */
    private static function pickNullableString(array $overlay, string $key, ?string $fallback): ?string
    {
        $val = $overlay[$key] ?? null;

        return is_string($val) && trim($val) !== '' ? trim($val) : $fallback;
    }

    /** @param array<string, mixed> $overlay @return list<string> */
    private function mergeOverlayShortcodeAliases(array $overlay): array
    {
        $scBlock = is_array($overlay['shortcode'] ?? null) ? $overlay['shortcode'] : [];
        $raw = $overlay['shortcode_aliases'] ?? ($scBlock['aliases'] ?? null);
        if (!is_array($raw)) {
            return $this->shortcodeAliases;
        }

        return self::uniqueStrings([...$this->shortcodeAliases, ...self::extractStringList($raw)], true);
    }

    /** @return array<string, array<string, mixed>> */
    private function mergeOverlayParameters(mixed $raw): array
    {
        if (!is_array($raw)) {
            return $this->parameters;
        }
        $merged = $this->parameters;
        foreach ($raw as $paramKey => $spec) {
            if (is_string($paramKey) && $paramKey !== '' && is_array($spec)) {
                $merged[$paramKey] = isset($merged[$paramKey]) ? array_replace($merged[$paramKey], $spec) : $spec;
            }
        }

        return $merged;
    }

    /** @return array{styles: list<string>, scripts: list<string>, dependencies: list<string>} */
    private function mergeOverlayAssets(mixed $raw): array
    {
        if (!is_array($raw)) {
            return $this->assets;
        }

        return [
            'styles'       => self::mergeStringField($this->assets['styles'], $raw, 'styles', false),
            'scripts'      => self::mergeStringField($this->assets['scripts'], $raw, 'scripts', false),
            'dependencies' => self::mergeStringField($this->assets['dependencies'], $raw, 'dependencies', false),
        ];
    }

    /** @return array{mode: string, ttl: int, vary_by: list<string>, tags: list<string>} */
    private function mergeOverlayCache(mixed $raw): array
    {
        if (!is_array($raw)) {
            return $this->cachePolicy;
        }

        return [
            'mode'    => self::pickNonEmptyString($raw, 'mode', $this->cachePolicy['mode']),
            'ttl'     => is_int($raw['ttl'] ?? null) && $raw['ttl'] >= 0 ? $raw['ttl'] : $this->cachePolicy['ttl'],
            'vary_by' => self::mergeStringField($this->cachePolicy['vary_by'], $raw, 'vary_by', true),
            'tags'    => self::mergeStringField($this->cachePolicy['tags'], $raw, 'tags', true),
        ];
    }

    private static function shortClassName(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');

        return $pos !== false ? substr($fqcn, $pos + 1) : $fqcn;
    }

    /** @return list<string> */
    private static function extractStringList(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return $out;
    }

    /** @param list<string> $values @return list<string> */
    private static function uniqueStrings(array $values, bool $lowercase): array
    {
        $seen = [];
        $out = [];
        foreach ($values as $val) {
            $clean = $lowercase ? strtolower(trim($val)) : trim($val);
            if ($clean !== '' && !isset($seen[$clean])) {
                $seen[$clean] = true;
                $out[] = $clean;
            }
        }

        return $out;
    }
}
