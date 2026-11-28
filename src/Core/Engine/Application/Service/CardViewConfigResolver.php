<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\CardViewConfig;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;

/**
 * Resolves the effective Business Card (`cards`) configuration for a module and filter.
 *
 * Cascade priority:
 *  1. Per-user customized `FilterMetadata::$cardConfig`
 *  2. Module declarative `ModuleMetadata::resolveCardsConfig()`
 *  3. Metadata-driven UIType heuristic derived from permitted fields and active filter columns
 *
 * Strictly enforces CBAC field visibility (`$permittedFields`) and blocks secret/password UITypes (`1008`).
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class CardViewConfigResolver
{
    private const array AVATAR_UITYPES = ['avatar_picker', 'logo_thumbnail', 'image_upload'];
    private const array SUBTITLE_CANDIDATES = ['job_title', 'c_o', 'position', 'role', 'username', 'tax_identifier'];
    private const array BADGE_CANDIDATES = ['status', 'helpdesk_role', 'ticket_status', 'project_status', 'type'];
    private const array PREFERRED_BODY_KEYS = [
        'organizations',
        'company_id',
        'email',
        'phone',
        'address_city',
        'tags',
        'locale',
        'timezone',
        'owner',
    ];

    /**
     * Resolves a safe, CBAC-filtered CardViewConfig for the active module and filter.
     *
     * @param array<int, FieldMetadata> $permittedFields Readable fields already filtered by PermissionGuard::canField.
     */
    public function resolve(ModuleMetadata $module, FilterMetadata $filter, array $permittedFields): CardViewConfig
    {
        $permittedMap = $this->buildPermittedFieldMap($permittedFields);
        $heuristic = $this->buildHeuristicConfig($filter, $permittedFields, $permittedMap);

        if ($filter->cardConfig instanceof CardViewConfig) {
            return $this->ensureTitleFallback($filter->cardConfig->filterPermitted($permittedMap), $heuristic);
        }

        $moduleRaw = $module->resolveCardsConfig();
        if ($moduleRaw !== []) {
            $fromModule = CardViewConfig::fromArray($moduleRaw)->filterPermitted($permittedMap);

            return $this->ensureTitleFallback($fromModule, $heuristic);
        }

        return $heuristic;
    }

    /**
     * Filters fields eligible to appear in the card customizer modal.
     *
     * @param array<int, FieldMetadata> $permittedFields
     * @return list<FieldMetadata>
     */
    public function filterEligibleCardFields(array $permittedFields): array
    {
        $eligible = [];
        foreach ($permittedFields as $field) {
            if (!self::isSecretField($field) && $field->isVisibleInList()) {
                $eligible[] = $field;
            }
        }

        return $eligible;
    }

    /**
     * Checks whether a field holds secret/credential material that must never render on cards.
     */
    public static function isSecretField(FieldMetadata $field): bool
    {
        return in_array($field->uitypeName, ['password_input', '1008', 'password', 'relation_1m_picklist'], true)
            || $field->fieldKey === 'password_hash';
    }

    /**
     * @param array<int, FieldMetadata> $permittedFields
     * @return array<string, bool>
     */
    public function buildPermittedFieldMap(array $permittedFields): array
    {
        $map = [];
        foreach ($permittedFields as $field) {
            if (!self::isSecretField($field) && $field->isVisibleInList()) {
                $map[$field->fieldKey] = true;
            }
        }

        return $map;
    }

    private function ensureTitleFallback(CardViewConfig $candidate, CardViewConfig $fallback): CardViewConfig
    {
        if ($candidate->titleFields !== []) {
            return $candidate;
        }

        return new CardViewConfig(
            avatarField:      $candidate->avatarField ?? $fallback->avatarField,
            titleFields:      $fallback->titleFields,
            subtitleField:    $candidate->subtitleField,
            badgeField:       $candidate->badgeField,
            bodyFields:       $candidate->bodyFields,
            density:          $candidate->density,
            showLabels:       $candidate->showLabels,
            hideEmpty:        $candidate->hideEmpty,
            showQuickActions: $candidate->showQuickActions,
        );
    }

    /**
     * @param array<int, FieldMetadata> $permittedFields
     * @param array<string, bool>       $permittedMap
     */
    private function buildHeuristicConfig(
        FilterMetadata $filter,
        array $permittedFields,
        array $permittedMap,
    ): CardViewConfig {
        $avatarField = $this->detectAvatarField($permittedFields);
        $titleFields = $this->detectTitleFields($permittedFields, $permittedMap, $filter);
        $used = array_fill_keys(array_filter(array_merge([$avatarField], $titleFields)), true);

        $subtitleField = $this->detectByCandidates(self::SUBTITLE_CANDIDATES, $permittedMap, $used);
        if ($subtitleField !== null) {
            $used[$subtitleField] = true;
        }

        $badgeField = $this->detectBadgeField($permittedFields, $permittedMap, $used);
        if ($badgeField !== null) {
            $used[$badgeField] = true;
        }

        $bodyFields = $this->detectBodyFields($filter, $permittedMap, $used);

        return new CardViewConfig(
            avatarField:      $avatarField,
            titleFields:      $titleFields,
            subtitleField:    $subtitleField,
            badgeField:       $badgeField,
            bodyFields:       $bodyFields,
            density:          CardViewConfig::DENSITY_STANDARD,
            showLabels:       false,
            hideEmpty:        true,
            showQuickActions: true,
        );
    }

    /** @param array<int, FieldMetadata> $fields */
    private function detectAvatarField(array $fields): ?string
    {
        foreach ($fields as $field) {
            if (!self::isSecretField($field) && in_array($field->uitypeName, self::AVATAR_UITYPES, true)) {
                return $field->fieldKey;
            }
        }

        return null;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, bool>       $permittedMap
     * @return list<string>
     */
    private function detectTitleFields(array $fields, array $permittedMap, FilterMetadata $filter): array
    {
        if (isset($permittedMap['first_name'], $permittedMap['last_name'])) {
            return ['first_name', 'last_name'];
        }
        $flaggedTitles = [];
        foreach ($fields as $field) {
            if ($field->isTitle && isset($permittedMap[$field->fieldKey])) {
                $flaggedTitles[] = $field->fieldKey;
            }
        }
        if ($flaggedTitles !== []) {
            return array_slice($flaggedTitles, 0, CardViewConfig::MAX_TITLE_FIELDS);
        }

        return $this->detectFallbackTitleField($permittedMap, $filter);
    }

    /**
     * @param array<string, bool> $permittedMap
     * @return list<string>
     */
    private function detectFallbackTitleField(array $permittedMap, FilterMetadata $filter): array
    {
        $candidates = array_merge(
            ['formatted_name', 'name', 'username', 'subject', 'title'],
            $filter->visibleFields
        );
        foreach ($candidates as $candidate) {
            if (isset($permittedMap[$candidate])) {
                return [$candidate];
            }
        }
        $firstKey = array_key_first($permittedMap);

        return $firstKey !== null ? [$firstKey] : [];
    }

    /**
     * @param list<string>        $candidates
     * @param array<string, bool> $permittedMap
     * @param array<string, bool> $used
     */
    private function detectByCandidates(array $candidates, array $permittedMap, array $used): ?string
    {
        foreach ($candidates as $key) {
            if (isset($permittedMap[$key]) && !isset($used[$key])) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, bool>       $permittedMap
     * @param array<string, bool>       $used
     */
    private function detectBadgeField(array $fields, array $permittedMap, array $used): ?string
    {
        $byName = $this->detectByCandidates(self::BADGE_CANDIDATES, $permittedMap, $used);
        if ($byName !== null) {
            return $byName;
        }
        foreach ($fields as $field) {
            if (
                $field->uitypeName === 'single_select'
                && $field->fieldKey !== 'special_access'
                && $field->fieldKey !== 'locale'
                && isset($permittedMap[$field->fieldKey])
                && !isset($used[$field->fieldKey])
            ) {
                return $field->fieldKey;
            }
        }

        return null;
    }

    /**
     * @param array<string, bool> $permittedMap
     * @param array<string, bool> $used
     * @return list<string>
     */
    private function detectBodyFields(FilterMetadata $filter, array $permittedMap, array $used): array
    {
        $selected = [];
        $candidates = array_merge(self::PREFERRED_BODY_KEYS, $filter->visibleFields);
        foreach ($candidates as $key) {
            if (
                isset($permittedMap[$key])
                && !isset($used[$key])
                && !isset($selected[$key])
                && !in_array($key, ['id', 'initials', 'color', 'special_access', 'created_at', 'updated_at'], true)
            ) {
                $selected[$key] = true;
                if (count($selected) >= 5) {
                    break;
                }
            }
        }

        return array_keys($selected);
    }
}
