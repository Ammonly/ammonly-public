<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Security\Tier\Policy\VisibilityAccessEvaluator;
use DateTimeImmutable;
use Exception;

/**
 * Evaluates CBAC-compliant dynamic display conditions for layout blocks, widgets, and modules.
 */
final readonly class ModuleDisplayConditionEvaluator
{
    private StorefrontViewAccessPolicy $viewAccessPolicy;

    public function __construct(?StorefrontViewAccessPolicy $viewAccessPolicy = null)
    {
        $this->viewAccessPolicy = $viewAccessPolicy ?? new StorefrontViewAccessPolicy();
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array<string, mixed> $context
     */
    public function shouldDisplay(array $conditions, array $context): bool
    {
        if ($conditions === []) {
            return true;
        }

        return $this->evaluateViewAccess($conditions, $context)
            && $this->evaluateLanguage($conditions, $context)
            && $this->evaluateMenuAssignment($conditions, $context)
            && self::matchesPageScope((string) ($conditions['show_on'] ?? 'both'), $context)
            && $this->evaluateCapabilities($conditions, $context)
            && $this->evaluateModuleRestrictions($conditions, $context)
            && $this->evaluateViewTypeRestrictions($conditions, $context)
            && $this->evaluatePublishWindow($conditions, $context);
    }

    /**
     * @param array<string, mixed> $pluginRow
     * @return array<string, mixed>
     */
    public function buildConditionsFromPluginRow(array $pluginRow): array
    {
        $conditions = [
            'language_code' => (string) ($pluginRow['language_code'] ?? '*'),
            'view_access' => $pluginRow['view_access'] ?? 'guest',
            'allowed_profile_ids' => $pluginRow['allowed_profile_ids'] ?? null,
            'allowed_access_ids' => $pluginRow['allowed_access_ids'] ?? null,
            'publish_up' => $pluginRow['publish_up'] ?? null, 'publish_down' => $pluginRow['publish_down'] ?? null,
            'owner' => $pluginRow['owner'] ?? null, 'co_owners' => $pluginRow['co_owners'] ?? null,
        ];
        $widgetType = strtolower(trim((string) ($pluginRow['widget_type'] ?? '')));
        $blockClass = trim((string) ($pluginRow['block_class'] ?? ''));
        if ($widgetType === 'document_folders_tree' || str_ends_with($blockClass, 'DocumentFoldersTreePluginBlock')) {
            $conditions['modules'] = ['documents'];
            $conditions['view_types'] = ['list'];
        }
        $assignment = strtolower(trim((string) ($pluginRow['menu_assignment'] ?? 'all')));
        $rawIds = trim((string) ($pluginRow['assigned_menu_ids'] ?? ''));
        $ids = ($rawIds !== '' && preg_match_all('/\d+/', $rawIds, $m) > 0)
            ? array_values(array_filter(array_map('intval', $m[0]))) : [];
        $this->appendParamConditions($conditions, $pluginRow['params_json'] ?? null);
        if ($assignment === 'none' || ($assignment === 'selected' && $ids === [])) {
            $conditions['menu_assignment_mode'] = 'none';
        } elseif ($assignment === 'selected') {
            $conditions['menu_item_ids'] = $ids;
        } elseif ($assignment === 'except' && $ids !== []) {
            $conditions['excluded_menu_ids'] = $ids;
        }

        return $conditions;
    }

    /** @param array<string, mixed> $conditions */
    private function appendParamConditions(array &$conditions, mixed $rawParamsJson): void
    {
        $params = is_string($rawParamsJson) && $rawParamsJson !== '' ? json_decode($rawParamsJson, true) : [];
        $conditions['include_child_items'] = !is_array($params)
            || !array_key_exists('include_child_items', $params)
            || (bool) $params['include_child_items'];
        if (!is_array($params)) {
            return;
        }
        if (isset($params['show_on']) && is_scalar($params['show_on'])) {
            $conditions['show_on'] = strtolower(trim((string) $params['show_on']));
        }
        $listKeys = ['capabilities', 'permissions', 'modules', 'excluded_modules', 'view_types', 'excluded_view_types'];
        foreach ($listKeys as $k) {
            if (isset($params[$k]) && is_array($params[$k]) && $params[$k] !== []) {
                $conditions[$k] = array_values($params[$k]);
            }
        }
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array<string, mixed> $context
     */
    private function evaluateViewAccess(array $conditions, array $context): bool
    {
        if (!array_key_exists('view_access', $conditions) || $conditions['view_access'] === '') {
            return VisibilityAccessEvaluator::matchesProfileAndAccessScope($context, $conditions);
        }
        $raw = $conditions['view_access'];
        if (!is_string($raw) && !is_array($raw)) {
            return false;
        }

        return $this->viewAccessPolicy->canAccess($raw, $context, $conditions);
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array<string, mixed> $context
     */
    private function evaluateLanguage(array $conditions, array $context): bool
    {
        $blockLang = strtolower(trim((string) ($conditions['language_code'] ?? '*')));
        if ($blockLang === '' || $blockLang === '*') {
            return true;
        }

        $activeLang = strtolower(trim((string) ($context['language_code'] ?? '*')));
        return $activeLang === '*' || $activeLang === $blockLang;
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array<string, mixed> $context
     */
    private function evaluateMenuAssignment(array $conditions, array $context): bool
    {
        if (($conditions['menu_assignment_mode'] ?? null) === 'none') {
            return false;
        }

        $currentMenuId = isset($context['menu_item_id']) && is_scalar($context['menu_item_id'])
            ? (int) $context['menu_item_id']
            : 0;
        $includeChildren = !array_key_exists('include_child_items', $conditions)
            || (bool) $conditions['include_child_items'];
        $candidateIds = $includeChildren && is_array($context['menu_lineage_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $context['menu_lineage_ids'])))
            : [];
        if ($currentMenuId > 0 && !in_array($currentMenuId, $candidateIds, true)) {
            array_unshift($candidateIds, $currentMenuId);
        }

        $excludedInts = $this->extractMenuIdList($conditions, 'excluded_menu_ids');
        $assignedInts = $this->extractMenuIdList($conditions, 'menu_item_ids');
        $isExcluded = $candidateIds !== [] && array_intersect($candidateIds, $excludedInts) !== [];
        $missingRequired = $assignedInts !== []
            && !in_array(0, $assignedInts, true)
            && ($candidateIds === [] || array_intersect($candidateIds, $assignedInts) === []);

        return !$isExcluded && !$missingRequired;
    }

    /**
     * @param array<string, mixed> $conditions
     * @return list<int>
     */
    private function extractMenuIdList(array $conditions, string $key): array
    {
        $raw = is_array($conditions[$key] ?? null) ? array_values($conditions[$key]) : [];

        return array_map(static fn(mixed $v): int => is_scalar($v) ? (int) $v : -1, $raw);
    }

    /**
     * Evaluates CBAC capabilities (`capabilities` / `permissions`).
     * Never inspects user roles; if legacy `roles` condition is supplied, fails closed unless
     * explicitly satisfied via CBAC capability evaluation (`can` callable or `capabilities` map).
     *
     * @param array<string, mixed> $conditions
     * @param array<string, mixed> $context
     */
    private function evaluateCapabilities(array $conditions, array $context): bool
    {
        $required = array_merge(
            is_array($conditions['capabilities'] ?? null) ? array_values($conditions['capabilities']) : [],
            is_array($conditions['permissions'] ?? null) ? array_values($conditions['permissions']) : [],
            is_array($conditions['roles'] ?? null) ? array_values($conditions['roles']) : []
        );

        if ($required === []) {
            return true;
        }

        foreach ($required as $req) {
            if (!is_string($req) || trim($req) === '' || !$this->hasCapability(trim($req), $context)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function hasCapability(string $capability, array $context): bool
    {
        if (isset($context['can']) && is_callable($context['can'])) {
            $parts = str_contains($capability, ':') ? explode(':', $capability, 2) : ['action', $capability];
            if (($context['can'])($parts[0], $parts[1]) === true) {
                return true;
            }
        }

        $capabilities = is_array($context['capabilities'] ?? null) ? $context['capabilities'] : [];
        if ($this->matchesCapabilityBuckets($capability, $capabilities)) {
            return true;
        }

        /** @var list<mixed> $userPermissions */
        $userPermissions = is_array($context['user_permissions'] ?? null) ? $context['user_permissions'] : [];

        return in_array($capability, $userPermissions, true);
    }

    /** @param array<string, mixed> $capabilities */
    private function matchesCapabilityBuckets(string $capability, array $capabilities): bool
    {
        if (($capabilities[$capability] ?? false) === true || in_array($capability, $capabilities, true)) {
            return true;
        }

        foreach (['canView', 'canTool', 'canAction', 'canField', 'canRecord'] as $bucket) {
            $group = is_array($capabilities[$bucket] ?? null) ? $capabilities[$bucket] : [];
            if (($group[$capability] ?? false) === true || in_array($capability, $group, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array<string, mixed> $context
     */
    private function evaluateModuleRestrictions(array $conditions, array $context): bool
    {
        $currentModule = (string) ($context['current_module'] ?? '');

        /** @var list<mixed> $excludedModules */
        $excludedModules = is_array($conditions['excluded_modules'] ?? null) ? $conditions['excluded_modules'] : [];
        if ($currentModule !== '' && in_array($currentModule, $excludedModules, true)) {
            return false;
        }

        /** @var list<mixed> $allowedModules */
        $allowedModules = is_array($conditions['modules'] ?? null) ? $conditions['modules'] : [];
        return $allowedModules === [] || in_array($currentModule, $allowedModules, true);
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array<string, mixed> $context
     */
    private function evaluateViewTypeRestrictions(array $conditions, array $context): bool
    {
        $currentViewType = strtolower(trim((string) ($context['view_type'] ?? '')));

        /** @var list<mixed> $excludedRaw */
        $excludedRaw = is_array($conditions['excluded_view_types'] ?? null)
            ? array_values($conditions['excluded_view_types'])
            : [];
        $excludedTypes = array_map(
            static fn(mixed $v): string => is_scalar($v) ? strtolower(trim((string) $v)) : '',
            $excludedRaw
        );
        if ($currentViewType !== '' && in_array($currentViewType, $excludedTypes, true)) {
            return false;
        }

        /** @var list<mixed> $allowedRaw */
        $allowedRaw = is_array($conditions['view_types'] ?? null) ? array_values($conditions['view_types']) : [];
        if ($allowedRaw === []) {
            return true;
        }
        $allowedTypes = array_values(array_filter(array_map(
            static fn(mixed $v): string => is_scalar($v) ? strtolower(trim((string) $v)) : '',
            $allowedRaw
        )));

        return $allowedTypes === [] || ($currentViewType !== '' && in_array($currentViewType, $allowedTypes, true));
    }

    /** @param array<string, mixed> $context */
    public static function matchesPageScope(string $showOn, array $context): bool
    {
        $norm = strtolower(trim($showOn));
        if ($norm !== 'listing' && $norm !== 'detail') {
            return true;
        }
        $kind = strtolower(trim((string) ($context['page_kind'] ?? '')));
        if ($kind === '') {
            $vt = strtolower(trim((string) ($context['view_type'] ?? '')));
            $detailTypes = ['detail', 'edit', 'create', 'single_article', 'shop_product', 'shop_service'];
            if (in_array($vt, $detailTypes, true)) {
                $kind = 'detail';
            } elseif ($vt !== '') {
                $kind = 'listing';
            }
        }

        return $kind === '' || $norm === $kind;
    }

    /** @param array<string, mixed> $conditions @param array<string, mixed> $context */
    private function evaluatePublishWindow(array $conditions, array $context): bool
    {
        $now = ($context['now'] ?? null) instanceof DateTimeImmutable ? $context['now'] : new DateTimeImmutable();

        return $this->isPublishUpSatisfied($conditions['publish_up'] ?? null, $now)
            && $this->isPublishDownSatisfied($conditions['publish_down'] ?? null, $now);
    }

    private function isPublishUpSatisfied(mixed $publishUpRaw, DateTimeImmutable $now): bool
    {
        if (!is_string($publishUpRaw) || trim($publishUpRaw) === '') {
            return true;
        }
        try {
            return $now >= new DateTimeImmutable(trim($publishUpRaw));
        } catch (Exception $e) {
            error_log('Module publish up date parsing failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @param list<array<string, mixed>> $plugins
     * @return list<array<string, mixed>>
     */
    public static function deduplicateByAssociationKey(array $plugins, string $activeLocale): array
    {
        $normLang = strtolower(trim($activeLocale));
        if ($normLang === '' || $normLang === '*' || count($plugins) < 2) {
            return $plugins;
        }
        $localizedKeys = [];
        foreach ($plugins as $row) {
            $assoc = trim((string) ($row['association_key'] ?? ''));
            $rowLang = strtolower(trim((string) ($row['language_code'] ?? '*')));
            if ($assoc !== '' && ($rowLang === $normLang || str_starts_with($rowLang, $normLang . '-'))) {
                $pos = (string) ($row['position_code'] ?? '');
                $localizedKeys[$pos . '::' . $assoc] = true;
            }
        }
        return array_values(array_filter($plugins, static function (array $row) use ($localizedKeys, $normLang): bool {
            $assoc = trim((string) ($row['association_key'] ?? ''));
            $rowLang = strtolower(trim((string) ($row['language_code'] ?? '*')));
            $isWildcard = $rowLang === '' || $rowLang === '*';
            if (!$isWildcard && $rowLang !== $normLang && !str_starts_with($rowLang, $normLang . '-')) {
                return false;
            }
            $pos = (string) ($row['position_code'] ?? '');

            return $assoc === '' || !$isWildcard || !isset($localizedKeys[$pos . '::' . $assoc]);
        }));
    }

    private function isPublishDownSatisfied(mixed $publishDownRaw, DateTimeImmutable $now): bool
    {
        if (!is_string($publishDownRaw) || trim($publishDownRaw) === '') {
            return true;
        }

        try {
            return $now <= new DateTimeImmutable(trim($publishDownRaw));
        } catch (Exception $e) {
            error_log('Module publish down date parsing failed: ' . $e->getMessage());
            return false;
        }
    }
}
