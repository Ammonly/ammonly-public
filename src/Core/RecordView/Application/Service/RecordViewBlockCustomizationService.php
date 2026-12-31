<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Application\DTO\SaveRecordViewPreferenceRequestDto;
use App\Core\RecordView\Domain\Model\RecordSectionBlockDescriptor;
use App\Core\RecordView\Domain\Model\RecordViewDefinition;
use App\Core\RecordView\Infrastructure\Repository\SqlRecordViewRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Application service authorizing and managing composable 360° Record View block palettes
 * and per-user layout preferences across `panel`, `helpdesk`, and `crm`.
 *
 * @package App\Core\RecordView\Application\Service
 */
final readonly class RecordViewBlockCustomizationService
{
    private RecordSectionBlockRegistry $registry;

    public function __construct(
        private ?PDO $pdo, private ?PermissionGuard $guard,
        private ?string $defaultPrefix = null, ?RecordSectionBlockRegistry $registry = null,
    ) {
        $this->registry = $registry ?? new RecordSectionBlockRegistry();
    }

    /** @return array{status: int, data?: array<string, mixed>, message?: string} */
    public function listAuthorizedBlocks(
        string $moduleName,
        string $viewSlug,
        PermissionContext $context,
        ?string $level = null,
        bool $ignoreUserPrefs = false,
    ): array {
        $gate = $this->authorizeModuleAccess($moduleName, $context, $level);
        if ($gate['status'] !== 200 || $this->pdo === null || $this->guard === null) {
            return $gate;
        }
        $prefix = $gate['prefix'];
        $safeSlug = RecordViewDefinition::sanitizeSlug($viewSlug);
        $baseCfg = $this->resolveBaseViewConfig($this->pdo, $prefix, $moduleName, $safeSlug);
        $userPrefs = $ignoreUserPrefs
            ? []
            : $this->registry->readUserPreferences(
                $this->pdo, $prefix, $context->actorUserId, $moduleName, $safeSlug
            );
        $effective = $this->registry->resolveEffectiveConfig($baseCfg, $userPrefs);
        $blocks = $this->registry->discoverAuthorizedBlocks(
            $this->pdo, $prefix, $moduleName, $context, $this->guard, $effective
        );

        return [
            'status' => 200,
            'data'   => [
                'module'                 => $moduleName,
                'view_slug'              => $safeSlug,
                'layout_archetype'       => $effective['layout_archetype'],
                'highlighted_relations'  => $effective['highlighted_relations'],
                'overflow_relations'     => $effective['overflow_relations'],
                'expanded_blocks'        => $effective['expanded_blocks'],
                'relation_block_configs' => $effective['relation_block_configs'],
                'visible_fields'         => $effective['visible_fields'],
                'highlighted_fields'     => $effective['highlighted_fields'],
                'fields_display_mode'    => $effective['fields_display_mode'],
                'hide_empty_fields'      => $effective['hide_empty_fields'],
                'hide_header_duplicates' => $effective['hide_header_duplicates'],
                'hide_empty_relations'   => $effective['hide_empty_relations'],
                'timeline_limit'         => $effective['timeline_limit'],
                'has_user_prefs'         => $userPrefs !== [],
                'blocks'                 => array_map(
                    static fn(RecordSectionBlockDescriptor $b): array => $b->toArray(), $blocks
                ),
            ],
        ];
    }

    /** @return array{status: int, data?: array<string, mixed>, message?: string} */
    public function savePreferences(
        string $moduleName, string $viewSlug, SaveRecordViewPreferenceRequestDto $dto,
        PermissionContext $context, ?string $level = null,
    ): array {
        $gate = $this->authorizeModuleAccess($moduleName, $context, $level);
        if ($gate['status'] !== 200 || $this->pdo === null || $this->guard === null) {
            return $gate;
        }
        $prefix = $gate['prefix'];
        $safeSlug = RecordViewDefinition::sanitizeSlug($viewSlug);
        $baseCfg = $this->resolveBaseViewConfig($this->pdo, $prefix, $moduleName, $safeSlug);
        $existing = $this->registry->readUserPreferences(
            $this->pdo, $prefix, $context->actorUserId, $moduleName, $safeSlug
        );
        $mergedPrefs = array_merge($existing, $dto->toPreferencesArray());
        $sanitized = $this->registry->resolveEffectiveConfig($baseCfg, $mergedPrefs);
        $toPersist = [
            'layout_archetype'       => $sanitized['layout_archetype'],
            'pinned_relations'       => $sanitized['pinned_relations'],
            'highlighted_relations'  => $sanitized['highlighted_relations'],
            'overflow_relations'     => $sanitized['overflow_relations'],
            'expanded_blocks'        => $sanitized['expanded_blocks'],
            'relation_block_configs' => $sanitized['relation_block_configs'],
            'hidden_blocks'          => $sanitized['hidden_blocks'],
            'display_modes'          => $sanitized['display_modes'],
            'empty_behaviors'        => $sanitized['empty_behaviors'],
            'block_zones'            => $sanitized['block_zones'],
            'pinned_fields'          => $sanitized['pinned_fields'],
            'visible_fields'         => $sanitized['visible_fields'],
            'highlighted_fields'     => $sanitized['highlighted_fields'],
            'fields_display_mode'    => $sanitized['fields_display_mode'],
            'hide_empty_fields'      => $sanitized['hide_empty_fields'],
            'hide_header_duplicates' => $sanitized['hide_header_duplicates'],
            'hide_empty_relations'   => $sanitized['hide_empty_relations'],
        ];
        if (is_bool($sanitized['show_fields_column'] ?? null)) {
            $toPersist['show_fields_column'] = $sanitized['show_fields_column'];
        }
        if ($sanitized['timeline_limit'] !== null) {
            $toPersist['timeline_limit'] = $sanitized['timeline_limit'];
        }
        if (!array_key_exists('visible_fields', $mergedPrefs)) {
            unset($toPersist['visible_fields']);
        }
        if (!array_key_exists('pinned_relations', $mergedPrefs)) {
            unset($toPersist['pinned_relations']);
        }
        $this->registry->saveUserPreferences(
            $this->pdo, $prefix, $context->actorUserId, $moduleName, $safeSlug, $toPersist
        );

        return [
            'status' => 200,
            'data'   => [
                'module' => $moduleName, 'view_slug' => $safeSlug,
                'layout_archetype' => $toPersist['layout_archetype'], 'preferences' => $toPersist,
            ],
        ];
    }

    /**
     * @return array{status: int, data?: array<string, mixed>, message?: string}
     */
    public function resetPreferences(
        string $moduleName,
        string $viewSlug,
        PermissionContext $context,
        ?string $level = null,
        ?string $scope = null,
    ): array {
        $gate = $this->authorizeModuleAccess($moduleName, $context, $level);
        if ($gate['status'] !== 200 || $this->pdo === null) {
            return $gate;
        }

        $prefix = $gate['prefix'];
        $safeSlug = RecordViewDefinition::sanitizeSlug($viewSlug);
        $normScope = strtolower(trim((string) $scope));
        if ($this->isPartialResetScope($normScope)) {
            $this->applyScopedPreferenceReset(
                $this->pdo, $prefix, $context->actorUserId, $moduleName, $safeSlug, $normScope
            );
        } else {
            $this->registry->resetUserPreferences(
                $this->pdo, $prefix, $context->actorUserId, $moduleName, $safeSlug
            );
        }
        $baseCfg = $this->resolveBaseViewConfig($this->pdo, $prefix, $moduleName, $safeSlug);
        $remainingUser = $this->registry->readUserPreferences(
            $this->pdo, $prefix, $context->actorUserId, $moduleName, $safeSlug
        );
        $moduleDefaults = $this->registry->resolveEffectiveConfig($baseCfg, $remainingUser);

        return [
            'status' => 200,
            'data'   => [
                'module'          => $moduleName,
                'view_slug'       => $safeSlug,
                'reset'           => true,
                'scope'           => $normScope,
                'module_defaults' => $moduleDefaults,
            ],
        ];
    }

    private function isPartialResetScope(string $normScope): bool
    {
        return in_array($normScope, ['fields', 'relations', 'timeline'], true) || str_starts_with($normScope, 'block:');
    }

    private function applyScopedPreferenceReset(
        PDO $pdo, string $prefix, int $userId, string $moduleName, string $safeSlug, string $normScope,
    ): void {
        $existing = $this->registry->readUserPreferences($pdo, $prefix, $userId, $moduleName, $safeSlug);
        if ($normScope === 'timeline') {
            unset($existing['timeline_limit']);
        } elseif (str_starts_with($normScope, 'block:')) {
            $targetBlockMod = substr($normScope, 6);
            if (is_array($existing['relation_block_configs'] ?? null)) {
                unset($existing['relation_block_configs'][$targetBlockMod]);
            }
        } else {
            $keys = $normScope === 'fields'
                ? [
                    'visible_fields', 'highlighted_fields', 'fields_display_mode',
                    'hide_empty_fields', 'hide_header_duplicates', 'pinned_fields', 'show_fields_column',
                ]
                : [
                    'layout_archetype', 'pinned_relations', 'highlighted_relations', 'overflow_relations',
                    'expanded_blocks', 'relation_block_configs', 'hidden_blocks', 'hide_empty_relations',
                    'display_modes', 'empty_behaviors', 'block_zones',
                ];
            foreach ($keys as $k) {
                unset($existing[$k]);
            }
        }
        if ($existing === []) {
            $this->registry->resetUserPreferences($pdo, $prefix, $userId, $moduleName, $safeSlug);
        } else {
            $this->registry->saveUserPreferences($pdo, $prefix, $userId, $moduleName, $safeSlug, $existing);
        }
    }

    /**
     * Resolves user-specific field layout preferences for `create_form` across all records of `$moduleName`.
     *
     * @return array{
     *     visible_fields: list<string>,
     *     has_explicit_visible_fields: bool,
     *     highlighted_fields: list<string>,
     *     fields_display_mode: string
     * }
     */
    public function resolveCreateFormPreferences(
        string $moduleName,
        ?PermissionContext $context,
        ?string $level = null,
    ): array {
        return $this->resolveSurfaceFieldPreferences($moduleName, 'create_form', $context, $level);
    }

    /**
     * Resolves merged `ModuleDefaultCache -> UserOverrideCache` field preferences for any record surface
     * (`default`, `summary_360`, `create_form`, `edit_form`, `configuration`).
     *
     * @return array<string, mixed>
     */
    public function resolveSurfaceFieldPreferences(
        string $moduleName,
        string $viewSlug,
        ?PermissionContext $context,
        ?string $level = null,
    ): array {
        $safeSlug = RecordViewDefinition::sanitizeSlug($viewSlug);
        $empty = [
            'view_slug'                   => $safeSlug,
            'visible_fields'              => [],
            'has_explicit_visible_fields' => false,
            'highlighted_fields'          => [],
            'fields_display_mode'         => '',
            'hide_empty_fields'           => false,
            'hide_header_duplicates'      => true,
            'show_fields_column'          => null,
            'has_user_override'           => false,
        ];
        if ($this->pdo === null) {
            return $empty;
        }
        $prefix = $context !== null ? $this->resolvePrefix($context, $level) : ($this->defaultPrefix ?? '');
        if ($prefix === '' || !TierRegistry::isValidPrefix($prefix)) {
            $prefix = AppTier::panel()->prefix();
        }
        $baseCfg = ModuleViewDefaultsCacheService::getSurfaceDefaults($this->pdo, $prefix, $moduleName, $safeSlug);
        $isCmsPrefix = AppTier::tryFromPrefix($prefix)?->hasCapability('cms') === true;
        $canReadUser = $context !== null && !$isCmsPrefix && $context->isAuthenticated() && $context->actorUserId > 0;
        $userPrefs = $canReadUser
            ? $this->registry->readUserPreferences($this->pdo, $prefix, $context->actorUserId, $moduleName, $safeSlug)
            : [];
        if ($baseCfg === [] && $userPrefs === []) {
            return $empty;
        }
        $effective = $this->registry->resolveEffectiveConfig($baseCfg, $userPrefs);

        return [
            'view_slug'                   => $safeSlug,
            'visible_fields'              => $effective['visible_fields'],
            'has_explicit_visible_fields' => $effective['has_explicit_visible_fields'],
            'highlighted_fields'          => $effective['highlighted_fields'],
            'fields_display_mode'         => $effective['fields_display_mode'],
            'hide_empty_fields'           => $effective['hide_empty_fields'],
            'hide_header_duplicates'      => $effective['hide_header_duplicates'],
            'show_fields_column'          => $effective['show_fields_column'] ?? null,
            'has_user_override'           => $userPrefs !== [],
        ];
    }

    /**
     * @return array{status: int, prefix: string, message?: string}
     */
    private function authorizeModuleAccess(
        string $moduleName,
        PermissionContext $context,
        ?string $level,
    ): array {
        $precheckError = $this->checkBasicPreconditions($moduleName, $context);
        if ($precheckError !== null) {
            return $precheckError;
        }

        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
            $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);
        } catch (PermissionDeniedException) {
            return ['status' => 403, 'prefix' => '', 'message' => 'Cross-tier access denied.'];
        }

        $prefix = $this->resolvePrefix($context, $safeLevel ?? $level);
        $isCmsPrefix = AppTier::tryFromPrefix($prefix)?->hasCapability('cms') === true;
        $allowed = !$isCmsPrefix
            && $this->guard !== null
            && $this->guard->canView($context, 'module', $moduleName);

        return $allowed
            ? ['status' => 200, 'prefix' => $prefix]
            : ['status' => 403, 'prefix' => '', 'message' => 'Insufficient permissions for target module.'];
    }

    /**
     * @return array{status: int, prefix: string, message: string}|null
     */
    private function checkBasicPreconditions(string $moduleName, PermissionContext $context): ?array
    {
        if (preg_match('/^[a-z0-9_]{1,64}$/', $moduleName) !== 1) {
            return ['status' => 404, 'prefix' => '', 'message' => 'Module not found.'];
        }
        if (!$context->isAuthenticated() || $context->actorUserId <= 0) {
            return ['status' => 401, 'prefix' => '', 'message' => 'Authentication required.'];
        }

        return ($this->pdo === null || $this->guard === null)
            ? ['status' => 403, 'prefix' => '', 'message' => 'Access denied.']
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveBaseViewConfig(PDO $pdo, string $prefix, string $moduleName, string $slug): array
    {
        $defs = (new SqlRecordViewRepository($pdo, $prefix))->findActiveForModule($moduleName, $prefix);
        $dbConfig = [];
        foreach ($defs as $def) {
            if ($def->slug === $slug) {
                $dbConfig = $def->config;
                break;
            }
        }
        if ($dbConfig === [] && isset($defs[0]) && !in_array($slug, ['create_form', 'edit_form'], true)) {
            $dbConfig = $defs[0]->config;
        }
        $modDefaults = ModuleViewDefaultsCacheService::getSurfaceDefaults($pdo, $prefix, $moduleName, $slug);

        return $modDefaults !== [] ? array_replace($dbConfig, $modDefaults) : $dbConfig;
    }

    private function resolvePrefix(PermissionContext $context, ?string $level): string
    {
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier !== null && !$actorTier->isControlPlane()) {
            return $actorTier->prefix();
        }
        $cleanLevel = strtolower(trim((string) $level));
        $mapped = $cleanLevel !== '' ? AppTier::tryFromProfile($cleanLevel)?->prefix() : null;
        if ($mapped !== null) {
            return $mapped;
        }
        $cand = ($this->defaultPrefix !== null && TierRegistry::isValidPrefix($this->defaultPrefix))
            ? $this->defaultPrefix
            : trim((new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix());

        return TierRegistry::isValidPrefix($cand) ? $cand : AppTier::workspace()->prefix();
    }
}
