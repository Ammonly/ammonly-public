<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\RecordView\Application\DTO\SaveRecordViewPreferenceRequestDto;
use App\Core\RecordView\Domain\Model\RecordLayoutArchetype;

/**
 * Sanitizes and merges per-user 360° Record View & Create Form preferences with base view definitions.
 */
final readonly class RecordViewPreferenceSanitizer
{
    public const string IDENT_PATTERN = '/^[a-z0-9_]{1,64}$/';
    public const string BLOCK_KEY_PATTERN = '/^(?:system|relation|section):[a-z0-9_]{1,64}$/';
    public const int DEFAULT_BLOCK_LIMIT = 5;

    /**
     * @param array<string, mixed> $viewConfig
     * @param array<string, mixed> $userPrefs
     * @return array<string, mixed>
     */
    public function sanitizeEffectiveConfig(
        array $viewConfig,
        array $userPrefs,
        RecordLayoutArchetype $defaultArchetype = RecordLayoutArchetype::WorkspaceThreeColumn,
    ): array {
        $rawArch = $this->pickString($userPrefs, $viewConfig, 'layout_archetype');
        $archetype = RecordLayoutArchetype::fromConfigValue($rawArch, $defaultArchetype);
        $hasExplicitPinned = array_key_exists('pinned_relations', $userPrefs)
            || array_key_exists('pinned_relations', $viewConfig);
        $hasExplicitVisibleFields = array_key_exists('visible_fields', $userPrefs)
            || array_key_exists('visible_fields', $viewConfig);
        $rawPinned = $this->pickArray(
            $userPrefs, $viewConfig, 'pinned_relations', RecordSectionBlockRegistry::DEFAULT_PINNED_RELATIONS
        );
        $rawFieldsMode = (string) ($this->pickString($userPrefs, $viewConfig, 'fields_display_mode') ?? '');
        $fieldsMode = in_array($rawFieldsMode, SaveRecordViewPreferenceRequestDto::ALLOWED_FIELD_DISPLAY_MODES, true)
            ? $rawFieldsMode : '';
        $rawTlLimit = $userPrefs['timeline_limit'] ?? $viewConfig['timeline_limit'] ?? null;
        $timelineLimit = (is_numeric($rawTlLimit) && (int) $rawTlLimit > 0)
            ? max(5, min(100, (int) $rawTlLimit)) : null;

        return array_merge($viewConfig, [
            'layout_archetype'            => $archetype->value,
            'has_explicit_pinned'         => $hasExplicitPinned,
            'has_explicit_visible_fields' => $hasExplicitVisibleFields,
            'pinned_relations'            => $this->filterListByPattern($rawPinned, self::IDENT_PATTERN),
            'highlighted_relations'       => $this->filterListByPattern(
                $this->pickArray($userPrefs, $viewConfig, 'highlighted_relations', []), self::IDENT_PATTERN
            ),
            'overflow_relations'          => $this->filterListByPattern(
                $this->pickArray($userPrefs, $viewConfig, 'overflow_relations', []), self::IDENT_PATTERN
            ),
            'expanded_blocks'             => $this->filterListByPattern(
                $this->pickArray($userPrefs, $viewConfig, 'expanded_blocks', []), self::BLOCK_KEY_PATTERN
            ),
            'relation_block_configs'      => $this->sanitizeRelationBlockConfigs(
                $this->mergeArray($viewConfig, $userPrefs, 'relation_block_configs')
            ),
            'hidden_blocks'               => $this->filterListByPattern(
                $this->pickArray($userPrefs, $viewConfig, 'hidden_blocks', []), self::BLOCK_KEY_PATTERN
            ),
            'display_modes'               => $this->sanitizeStringMap(
                $this->mergeArray($viewConfig, $userPrefs, 'display_modes')
            ),
            'empty_behaviors'             => $this->sanitizeStringMap(
                $this->mergeArray($viewConfig, $userPrefs, 'empty_behaviors')
            ),
            'block_zones'                 => $this->sanitizeZoneMap(
                $this->mergeArray($viewConfig, $userPrefs, 'block_zones'), $archetype
            ),
            'pinned_fields'               => $this->filterListByPattern(
                $this->pickArray($userPrefs, $viewConfig, 'pinned_fields', []), self::IDENT_PATTERN
            ),
            'visible_fields'              => $this->filterListByPattern(
                $this->pickArray($userPrefs, $viewConfig, 'visible_fields', []), self::IDENT_PATTERN
            ),
            'highlighted_fields'          => $this->filterListByPattern(
                $this->pickArray($userPrefs, $viewConfig, 'highlighted_fields', []), self::IDENT_PATTERN
            ),
            'fields_display_mode'         => $fieldsMode,
            'hide_empty_fields'           => (bool) (
                $userPrefs['hide_empty_fields'] ?? $viewConfig['hide_empty_fields'] ?? false
            ),
            'hide_header_duplicates'      => (bool) (
                $userPrefs['hide_header_duplicates'] ?? $viewConfig['hide_header_duplicates'] ?? true
            ),
            'hide_empty_relations'        => (bool) (
                $userPrefs['hide_empty_relations'] ?? $viewConfig['hide_empty_relations'] ?? true
            ),
            'show_fields_column'          => $this->pickNullableBool($userPrefs, $viewConfig, 'show_fields_column'),
            'timeline_limit'              => $timelineLimit,
        ]);
    }

    /**
     * @param array<mixed, mixed> $raw
     * @return array<string, array<string, mixed>>
     */
    public function sanitizeRelationBlockConfigs(array $raw): array
    {
        $out = [];
        foreach ($raw as $rawMod => $cfg) {
            $mod = strtolower(trim((string) $rawMod));
            if (preg_match(self::IDENT_PATTERN, $mod) !== 1 || !is_array($cfg)) {
                continue;
            }
            $entry = $this->sanitizeSingleBlockConfig($cfg);
            if ($entry !== null) {
                $out[$mod] = $entry;
            }
        }

        return $out;
    }

    /**
     * @param array<mixed, mixed> $cfg
     * @return array<string, mixed>|null
     */
    private function sanitizeSingleBlockConfig(array $cfg): ?array
    {
        $filterId = max(0, (int) ($cfg['filter_id'] ?? 0));
        $rawStatus = trim((string) ($cfg['status'] ?? ''));
        $status = preg_match('/^[\p{L}\p{N}_\- ]{1,64}$/u', $rawStatus) === 1 ? $rawStatus : '';
        $rawLimit = isset($cfg['limit']) ? (int) $cfg['limit'] : self::DEFAULT_BLOCK_LIMIT;
        $limit = max(1, min(25, $rawLimit));
        $cols = is_array($cfg['columns'] ?? null)
            ? array_slice($this->filterListByPattern($cfg['columns'], self::IDENT_PATTERN), 0, 3)
            : [];
        $showControls = !empty($cfg['show_controls']);
        [$sortBy, $sortDir] = $this->sanitizeSortPair($cfg);

        $hasCustom = $filterId > 0 || $status !== '' || $limit !== self::DEFAULT_BLOCK_LIMIT
            || $cols !== [] || $showControls || $sortBy !== '';
        if (!$hasCustom) {
            return null;
        }
        $entry = [
            'filter_id' => $filterId,
            'status'    => $status,
            'limit'     => $limit,
            'columns'   => $cols,
        ];
        if ($showControls) {
            $entry['show_controls'] = true;
        }
        if ($sortBy !== '') {
            $entry['sort_by'] = $sortBy;
            $entry['sort_dir'] = $sortDir;
        }

        return $entry;
    }

    /**
     * @param array<mixed, mixed> $cfg
     * @return array{0: string, 1: string}
     */
    private function sanitizeSortPair(array $cfg): array
    {
        $rawSortBy = strtolower(trim((string) ($cfg['sort_by'] ?? '')));
        $isValidSort = $rawSortBy === 'primary' || preg_match(self::IDENT_PATTERN, $rawSortBy) === 1;
        if (!$isValidSort) {
            return ['', ''];
        }
        $rawSortDir = strtolower(trim((string) ($cfg['sort_dir'] ?? '')));
        $sortDir = in_array($rawSortDir, ['asc', 'desc'], true) ? $rawSortDir : 'asc';

        return [$rawSortBy, $sortDir];
    }

    /** @param array<mixed> $raw @return list<string> */
    public function filterListByPattern(array $raw, string $pattern): array
    {
        $out = [];
        foreach ($raw as $item) {
            $val = strtolower(trim((string) $item));
            if (preg_match($pattern, $val) === 1 && !in_array($val, $out, true)) {
                $out[] = $val;
            }
        }

        return $out;
    }

    /** @param array<mixed, mixed> $raw @return array<string, string> */
    private function sanitizeStringMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            $key = strtolower(trim((string) $k));
            $val = strtolower(trim((string) $v));
            if (preg_match(self::BLOCK_KEY_PATTERN, $key) === 1 && preg_match('/^[a-z0-9_]{1,32}$/', $val) === 1) {
                $out[$key] = $val;
            }
        }

        return $out;
    }

    /** @param array<mixed, mixed> $raw @return array<string, string> */
    private function sanitizeZoneMap(array $raw, RecordLayoutArchetype $arch): array
    {
        $allowed = $arch->allowedZones();

        return array_filter(
            $this->sanitizeStringMap($raw),
            static fn(string $zone): bool => in_array($zone, $allowed, true)
        );
    }

    /** @param array<string, mixed> $primary @param array<string, mixed> $fallback */
    private function pickNullableBool(array $primary, array $fallback, string $key): ?bool
    {
        if (array_key_exists($key, $primary) && $primary[$key] !== null) {
            return (bool) $primary[$key];
        }

        return (array_key_exists($key, $fallback) && $fallback[$key] !== null) ? (bool) $fallback[$key] : null;
    }

    /** @param array<string, mixed> $primary @param array<string, mixed> $fallback */
    private function pickString(array $primary, array $fallback, string $key): ?string
    {
        if (is_string($primary[$key] ?? null)) {
            return $primary[$key];
        }

        return is_string($fallback[$key] ?? null) ? $fallback[$key] : null;
    }

    /** @param array<string, mixed> $primary @param array<string, mixed> $fallback @param array<mixed> $default */
    private function pickArray(array $primary, array $fallback, string $key, array $default): array
    {
        if (array_key_exists($key, $primary) && is_array($primary[$key])) {
            return $primary[$key];
        }

        return is_array($fallback[$key] ?? null) ? $fallback[$key] : $default;
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $override @return array<mixed, mixed> */
    private function mergeArray(array $base, array $override, string $key): array
    {
        return array_merge(
            is_array($base[$key] ?? null) ? $base[$key] : [],
            is_array($override[$key] ?? null) ? $override[$key] : []
        );
    }
}
