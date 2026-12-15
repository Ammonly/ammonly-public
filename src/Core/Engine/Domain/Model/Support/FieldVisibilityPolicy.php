<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Encapsulates view visibility policies, hidden view parsers, and bulk edit eligibility for FieldMetadata.
 *
 * @package App\Core\Engine\Domain\Model\Support
 */
final readonly class FieldVisibilityPolicy
{
    private const array EXCLUDED_CREATE_UITYPES = ['favorite', 'pin', 'pinned', 'autonumber', 'relation_mm_badges'];

    private const array EXCLUDED_CREATE_KEYS = [
        'id',
        'created_at',
        'updated_at',
        'created_by',
        'c_uid',
        'c_etag',
        'c_name',
        'sync_status',
        'last_sync_at',
        'total_runs',
        'last_run_at',
        'record_status',
        'special_access',
        'sequence',
        'formatted_name',
        'is_favorite',
        'is_pinned',
    ];

    private const array NON_BULK_EDITABLE_KEYS = [
        'id',
        'created_at',
        'updated_at',
        'created_by',
        'updated_by',
        'conditions',
    ];

    private const array NON_BULK_EDITABLE_UITYPES = [
        'autonumber',
        'prefix_number',
        'filter_conditions',
        'json_display',
        'relation_mm_badges',
    ];

    /**
     * Checks whether field is marked as hidden in a specific view mode.
     */
    public function isHiddenInView(?string $hiddenViews, string $view): bool
    {
        if ($hiddenViews === null || $hiddenViews === '') {
            return false;
        }

        $views = str_contains($hiddenViews, '[')
            ? FieldMetadataHydrator::decodeJsonArray($hiddenViews)
            : array_map('trim', explode(',', $hiddenViews));

        return in_array(strtolower($view), array_map('strtolower', $views), true);
    }

    /**
     * Checks if field should be visible in detail view.
     *
     * @param array<string, mixed> $validationRules
     */
    public function isVisibleInDetail(
        ?string $hiddenViews,
        array $validationRules,
        string $fieldKey = ''
    ): bool {
        if ($this->isHiddenInView($hiddenViews, 'detail')) {
            return false;
        }

        if (in_array($fieldKey, ['password', 'password_hash'], true)) {
            return true;
        }

        return (bool) ($validationRules['is_visible_detail'] ?? true);
    }

    /**
     * Checks if field should be visible in create form.
     *
     * @param array<string, mixed> $validationRules
     */
    public function isVisibleInCreate(
        ?string $hiddenViews,
        bool $isReadonly,
        bool $isSystem,
        string $uitypeName,
        string $fieldKey,
        array $validationRules
    ): bool {
        if (
            $this->isHiddenInView($hiddenViews, 'create')
            || ($isReadonly && $isSystem)
            || $this->isExcludedCreateField($uitypeName, $fieldKey)
        ) {
            return false;
        }

        return isset($validationRules['is_visible_create'])
            ? (bool) $validationRules['is_visible_create']
            : true;
    }

    /**
     * Checks if field key or uitype is excluded from create form.
     */
    public function isExcludedCreateField(string $uitypeName, string $fieldKey): bool
    {
        return in_array($uitypeName, self::EXCLUDED_CREATE_UITYPES, true)
            || in_array($fieldKey, self::EXCLUDED_CREATE_KEYS, true);
    }

    /**
     * Checks if field should be visible in quick create form.
     *
     * @param array<string, mixed> $validationRules
     */
    public function isVisibleInQuickCreate(
        bool $isVisibleInCreate,
        array $validationRules,
        bool $isQuickCreate
    ): bool {
        if (!$isVisibleInCreate) {
            return false;
        }

        if (isset($validationRules['is_visible_quick_create'])) {
            return (bool) $validationRules['is_visible_quick_create'];
        }

        return $isQuickCreate;
    }

    /**
     * Checks if field should be visible in edit form.
     *
     * @param array<string, mixed> $validationRules
     */
    public function isVisibleInEdit(
        ?string $hiddenViews,
        string $uitypeName,
        string $fieldKey,
        array $validationRules
    ): bool {
        if (
            $this->isHiddenInView($hiddenViews, 'edit')
            || in_array($uitypeName, ['favorite', 'pin', 'pinned', 'relation_mm_badges'], true)
            || in_array($fieldKey, ['is_favorite', 'is_pinned'], true)
        ) {
            return false;
        }

        return isset($validationRules['is_visible_edit'])
            ? (bool) $validationRules['is_visible_edit']
            : true;
    }

    /**
     * Determines whether field can be modified in bulk operations.
     */
    public function isBulkEditable(
        bool $isReadonly,
        bool $isSystem,
        string $fieldKey,
        string $uitypeName
    ): bool {
        if ($isReadonly || $isSystem) {
            return false;
        }

        if (in_array($fieldKey, self::NON_BULK_EDITABLE_KEYS, true)) {
            return false;
        }

        return !in_array($uitypeName, self::NON_BULK_EDITABLE_UITYPES, true);
    }

    /**
     * Checks if field should be visible in Summary Mode (Mode C: summary or user-required fields).
     * Excludes fields automatically populated by the system (e.g. created_at, updated_at, id).
     */
    public function isVisibleInSummaryMode(
        bool $isSummary,
        bool $isMandatory,
        bool $isReadonly,
        string $uitypeName,
        string $fieldKey
    ): bool {
        if (
            $isReadonly
            || $this->isExcludedCreateField($uitypeName, $fieldKey)
            || in_array($fieldKey, ['updated_by', 'deleted_at', 'is_system'], true)
        ) {
            return false;
        }

        return $isSummary || $isMandatory;
    }
}
