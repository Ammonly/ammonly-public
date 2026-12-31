<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Hook\MetadataCatalogCacheInvalidationHook;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\CardViewConfig;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Application\DTO\{
    ResetModuleUserViewOverridesRequestDto, SaveModuleViewDefaultsRequestDto
};
use App\Core\RecordView\Domain\Model\RecordViewDefinition;
use App\Core\RecordView\Infrastructure\Repository\SqlModuleViewDefaultsRepository;
use App\Core\Sync\Application\DTO\ViewDefaultsSystemSyncDto;
use App\Core\Sync\Application\Service\OneWayPanelSyncHubService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use PDO;

/**
 * Application service managing authoritative module-level default view configurations
 * (`Panel -> [Tier] -> Modules`) and downward S2S propagation via `OneWayPanelSyncHubService`.
 */
final readonly class ModuleViewDefaultsManagementService
{
    private const array ALLOWED_COLLECTION_VIEWS = [
        'list', 'cards', 'grid', 'calendar', 'kanban', 'gantt', 'tree', 'dashboard',
    ];

    private SqlModuleViewDefaultsRepository $repo;
    private RecordViewPreferenceSanitizer $sanitizer;
    private AppTier $localTier;

    /** @param (Closure(AppTier, array<string, mixed>): bool)|null $downwardSyncSender */
    public function __construct(
        private ?PDO $pdo,
        private ?PermissionGuard $guard = null,
        ?AppTier $localTier = null,
        ?SqlModuleViewDefaultsRepository $repo = null,
        ?RecordViewPreferenceSanitizer $sanitizer = null,
        private ?Closure $downwardSyncSender = null,
        private ?string $projectRoot = null,
    ) {
        $this->localTier = $localTier ?? (new TierPrefixResolver(pdo: $pdo))->resolveTier();
        $this->repo = $repo ?? new SqlModuleViewDefaultsRepository();
        $this->sanitizer = $sanitizer ?? new RecordViewPreferenceSanitizer();
    }

    /** @return array{status: int, data?: array<string, mixed>, message?: string} */
    public function getViewDefaults(string $tierSlug, string $moduleName, PermissionContext $ctx): array
    {
        $gate = $this->authorizeAndResolveTarget($tierSlug, $moduleName, $ctx, 'read');
        if ($gate['status'] !== 200 || $this->pdo === null) {
            return $gate;
        }
        /** @var AppTier $targetTier */
        $targetTier = $gate['tier'];
        /** @var array<string, mixed> $row */
        $row = $gate['row'];
        $decoded = $this->decodeStoredDefaults($row['view_defaults_json'] ?? null);
        $cardsRaw = $this->decodeStoredDefaults($row['cards_config_json'] ?? null);
        if (!isset($decoded['cards']) && $cardsRaw !== []) {
            $decoded['cards'] = $cardsRaw;
        }

        return [
            'status' => 200,
            'data'   => [
                'module'        => (string) $row['name'],
                'module_id'     => (int) $row['id'],
                'tier'          => $targetTier->value,
                'default_view'  => (string) ($row['default_view'] ?? 'list'),
                'has_defaults'  => $decoded !== [],
                'view_defaults' => $decoded,
            ],
        ];
    }

    /** @return array{status: int, data?: array<string, mixed>, message?: string} */
    public function saveViewDefaults(
        string $tierSlug, string $moduleName, SaveModuleViewDefaultsRequestDto $dto, PermissionContext $ctx,
    ): array {
        $gate = $this->authorizeAndResolveTarget($tierSlug, $moduleName, $ctx, 'edit');
        if ($gate['status'] !== 200 || $this->pdo === null) {
            return $gate;
        }
        /** @var AppTier $targetTier */
        $targetTier = $gate['tier'];
        /** @var array<string, mixed> $row */
        $row = $gate['row'];
        $current = $this->decodeStoredDefaults($row['view_defaults_json'] ?? null);
        [$next, $cardsSync, $defaultViewSync] = $dto->resetScope
            ? $this->applyScopeReset($current, $dto->scope, $dto->viewSlug)
            : $this->applyScopeUpdate($current, $dto);

        $localPrefix = $this->localTier->prefix();
        $this->repo->updateModuleViewDefaults(
            $this->pdo, $localPrefix, (int) $row['id'], $next, $cardsSync, $defaultViewSync
        );
        $clearedLocal = ($dto->clearUserOverrides && $targetTier === $this->localTier)
            ? $this->repo->clearUserViewOverrides(
                $this->pdo, $localPrefix, (int) $row['id'], (string) $row['name'], $dto->scope, $dto->viewSlug
            )
            : 0;
        MetadataCatalogCacheInvalidationHook::purgeCompiledTierMetadata($this->localTier, $this->projectRoot);

        $syncedDownward = $this->propagateDownwardIfNeeded($targetTier, [
            'operation'            => 'save_defaults',
            'module_name'          => (string) $row['name'],
            'view_defaults'        => $next,
            'cards_sync'           => $cardsSync,
            'default_view_sync'    => $defaultViewSync,
            'clear_user_overrides' => $dto->clearUserOverrides,
            'override_scope'       => $dto->scope,
            'view_slug'            => $dto->viewSlug,
        ]);

        return [
            'status' => 200,
            'data'   => [
                'module' => (string) $row['name'], 'tier' => $targetTier->value, 'scope' => $dto->scope,
                'reset_scope' => $dto->resetScope, 'cleared_overrides' => $clearedLocal,
                'synced_to_tier' => $syncedDownward, 'view_defaults' => $next,
            ],
        ];
    }

    /** @return array{status: int, data?: array<string, mixed>, message?: string} */
    public function resetUserViewOverrides(
        string $tierSlug, string $moduleName, ResetModuleUserViewOverridesRequestDto $dto, PermissionContext $ctx,
    ): array {
        $gate = $this->authorizeAndResolveTarget($tierSlug, $moduleName, $ctx, 'edit');
        if ($gate['status'] !== 200 || $this->pdo === null) {
            return $gate;
        }
        /** @var AppTier $targetTier */
        $targetTier = $gate['tier'];
        /** @var array<string, mixed> $row */
        $row = $gate['row'];
        $clearedLocal = $targetTier === $this->localTier
            ? $this->repo->clearUserViewOverrides(
                $this->pdo, $this->localTier->prefix(), (int) $row['id'],
                (string) $row['name'], $dto->scope, $dto->viewSlug
            )
            : 0;
        $syncedDownward = $this->propagateDownwardIfNeeded($targetTier, [
            'operation' => 'clear_overrides', 'module_name' => (string) $row['name'],
            'clear_user_overrides' => true, 'override_scope' => $dto->scope, 'view_slug' => $dto->viewSlug,
        ]);

        return [
            'status' => 200,
            'data'   => [
                'module' => (string) $row['name'], 'tier' => $targetTier->value, 'scope' => $dto->scope,
                'cleared_overrides' => $clearedLocal, 'synced_to_tier' => $syncedDownward,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function applyInboundTierSync(AppTier $tier, ViewDefaultsSystemSyncDto $dto): array
    {
        if ($this->pdo === null) {
            return ['updated' => false, 'cleared' => 0];
        }
        $prefix = $tier->prefix();
        $row = $this->repo->findModuleCatalogRow($this->pdo, $prefix, $dto->moduleName, $tier);
        $moduleId = is_array($row) ? (int) ($row['id'] ?? 0) : 0;
        $updated = ($dto->operation === 'save_defaults' && $moduleId > 0)
            && $this->repo->updateModuleViewDefaults(
                $this->pdo, $prefix, $moduleId,
                is_array($dto->viewDefaults) ? $dto->viewDefaults : [],
                $dto->cardsSync, $dto->defaultViewSync
            );
        $cleared = ($dto->clearUserOverrides || $dto->operation === 'clear_overrides')
            ? $this->repo->clearUserViewOverrides(
                $this->pdo, $prefix, $moduleId, $dto->moduleName, $dto->overrideScope, $dto->viewSlug
            )
            : 0;
        MetadataCatalogCacheInvalidationHook::purgeCompiledTierMetadata($tier, $this->projectRoot);

        return ['tier' => $tier->value, 'module' => $dto->moduleName, 'updated' => $updated, 'cleared' => $cleared];
    }

    /**
     * @param array<string, mixed> $current
     * @return array{0: array<string, mixed>, 1: ?array<string, mixed>, 2: ?string}
     */
    private function applyScopeUpdate(array $current, SaveModuleViewDefaultsRequestDto $dto): array
    {
        $prefs = is_array($dto->preferences) ? $dto->preferences : [];
        $next = $current;
        $cardsSync = null;
        $defaultViewSync = null;
        if ($dto->scope === 'surface') {
            $slug = RecordViewDefinition::sanitizeSlug($dto->viewSlug ?? 'default');
            $existing = is_array($next['surfaces'][$slug] ?? null) ? $next['surfaces'][$slug] : [];
            $next['surfaces'] = is_array($next['surfaces'] ?? null) ? $next['surfaces'] : [];
            $next['surfaces'][$slug] = $this->sanitizeSurfacePrefs($existing, $prefs);
        } elseif ($dto->scope === 'cards') {
            $cardsSync = $this->sanitizeCardsPrefs($prefs);
            $next['cards'] = $cardsSync;
        } elseif ($dto->scope === 'collection') {
            $col = $this->sanitizeCollectionPrefs($prefs);
            $next['collection'] = $col;
            $defaultViewSync = is_string($col['default_view'] ?? null) ? $col['default_view'] : null;
        } elseif ($dto->scope === 'datagrid') {
            $next['datagrid'] = $this->sanitizeDatagridPrefs($prefs);
        }

        return [$next, $cardsSync, $defaultViewSync];
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $prefs
     * @return array<string, mixed>
     */
    private function sanitizeSurfacePrefs(array $existing, array $prefs): array
    {
        $sanitized = $this->sanitizer->sanitizeEffectiveConfig($existing, $prefs);
        unset($sanitized['has_explicit_pinned'], $sanitized['has_explicit_visible_fields']);
        if (!array_key_exists('visible_fields', $prefs) && !array_key_exists('visible_fields', $existing)) {
            unset($sanitized['visible_fields']);
        }
        if (!array_key_exists('pinned_relations', $prefs) && !array_key_exists('pinned_relations', $existing)) {
            unset($sanitized['pinned_relations']);
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $prefs
     * @return array<string, mixed>
     */
    private function sanitizeCardsPrefs(array $prefs): array
    {
        $cardsArr = CardViewConfig::fromArray($prefs)->toArray();
        $letter = strtolower(trim((string) ($prefs['letter_field'] ?? '')));
        if ($letter !== '') {
            $cardsArr['letter_field'] = $letter;
        }

        return $cardsArr;
    }

    /**
     * @param array<string, mixed> $current
     * @return array{0: array<string, mixed>, 1: ?array<string, mixed>, 2: ?string}
     */
    private function applyScopeReset(array $current, string $scope, ?string $viewSlug): array
    {
        if ($scope === 'all') {
            return [[], [], null];
        }
        $next = $current;
        if ($scope === 'surface') {
            $slug = RecordViewDefinition::sanitizeSlug($viewSlug ?? 'default');
            if (is_array($next['surfaces'] ?? null)) {
                unset($next['surfaces'][$slug]);
                if ($next['surfaces'] === []) {
                    unset($next['surfaces']);
                }
            }
            return [$next, null, null];
        }
        unset($next[$scope]);

        return [$next, $scope === 'cards' ? [] : null, null];
    }

    /** @param array<string, mixed> $prefs @return array<string, mixed> */
    private function sanitizeDatagridPrefs(array $prefs): array
    {
        $cols = is_array($prefs['columns'] ?? null)
            ? $this->sanitizer->filterListByPattern($prefs['columns'], RecordViewPreferenceSanitizer::IDENT_PATTERN)
            : [];
        $out = ['columns' => $cols];
        $letter = strtolower(trim((string) ($prefs['letter_field'] ?? '')));
        if ($letter === 'none' || preg_match(RecordViewPreferenceSanitizer::IDENT_PATTERN, $letter) === 1) {
            $out['letter_field'] = $letter;
        }
        $sortBy = strtolower(trim((string) ($prefs['sort_by'] ?? '')));
        if (preg_match(RecordViewPreferenceSanitizer::IDENT_PATTERN, $sortBy) === 1) {
            $out['sort_by'] = $sortBy;
        }
        $sortDir = strtoupper(trim((string) ($prefs['sort_order'] ?? '')));
        if (in_array($sortDir, ['ASC', 'DESC'], true)) {
            $out['sort_order'] = $sortDir;
        }

        return $out;
    }

    /** @param array<string, mixed> $prefs @return array<string, mixed> */
    private function sanitizeCollectionPrefs(array $prefs): array
    {
        $out = [];
        $defView = strtolower(trim((string) ($prefs['default_view'] ?? '')));
        if (in_array($defView, self::ALLOWED_COLLECTION_VIEWS, true)) {
            $out['default_view'] = $defView;
        }
        $tabsStyle = strtolower(trim((string) ($prefs['filter_tabs_style'] ?? '')));
        if (in_array($tabsStyle, ['full', 'icons_only'], true)) {
            $out['filter_tabs_style'] = $tabsStyle;
        }
        $perPage = is_numeric($prefs['per_page'] ?? null) ? (int) $prefs['per_page'] : 0;
        if ($perPage >= 5 && $perPage <= 250) {
            $out['per_page'] = $perPage;
        }

        return $out;
    }

    /** @param array<string, mixed> $syncPayload */
    private function propagateDownwardIfNeeded(AppTier $targetTier, array $syncPayload): bool
    {
        if (!$this->localTier->isControlPlane() || $targetTier->isControlPlane() || $this->pdo === null) {
            return false;
        }
        if ($this->downwardSyncSender !== null) {
            return ($this->downwardSyncSender)($targetTier, $syncPayload);
        }

        return OneWayPanelSyncHubService::fromPanelPdo($this->pdo, $this->projectRoot)
            ->callSystemPlane($targetTier, 'PUT', '/sync/view-defaults', $syncPayload)
            ->isSuccessful();
    }

    /** @return array{status: int, tier?: AppTier, row?: array<string, mixed>, message?: string} */
    private function authorizeAndResolveTarget(
        string $tierSlug, string $moduleName, PermissionContext $ctx, string $action,
    ): array {
        $authErr = $this->checkCallerPermissions($ctx, $action);
        if ($authErr !== null || $this->pdo === null) {
            return $authErr ?? ['status' => 403, 'message' => 'Access denied.'];
        }
        $targetTier = AppTier::tryFromProfile(strtolower(trim($tierSlug)));
        $cleanMod = strtolower(trim($moduleName));
        $validTarget = $targetTier !== null && preg_match('/^[a-z0-9_.-]{1,64}$/', $cleanMod) === 1;
        $row = $validTarget
            ? $this->repo->findModuleCatalogRow($this->pdo, $this->localTier->prefix(), $cleanMod, $targetTier)
            : null;

        return ($targetTier !== null && $row !== null)
            ? ['status' => 200, 'tier' => $targetTier, 'row' => $row]
            : ['status' => 404, 'message' => 'Target tier or module not found.'];
    }

    /** @return array{status: int, message: string}|null */
    private function checkCallerPermissions(PermissionContext $ctx, string $action): ?array
    {
        if (!$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return ['status' => 401, 'message' => 'Authentication required.'];
        }
        $actorTier = AppTier::tryFromTierId($ctx->actorTierId) ?? $this->localTier;

        return (!$actorTier->isControlPlane() || !$this->isAuthorized($ctx, $action) || $this->pdo === null)
            ? ['status' => 403, 'message' => 'Access denied to module view defaults management.']
            : null;
    }

    private function isAuthorized(PermissionContext $ctx, string $action): bool
    {
        if ($this->guard === null) {
            return false;
        }
        if ($this->guard->canTool($ctx, 'module_builder')) {
            return true;
        }

        return $action === 'read'
            ? ($this->guard->canView($ctx, 'system_modules', 'system_modules')
                || $this->guard->canAction($ctx, 'read', 'system_modules'))
            : $this->guard->canAction($ctx, $action, 'system_modules');
    }

    /** @return array<string, mixed> */
    private function decodeStoredDefaults(mixed $raw): array
    {
        $decoded = (is_string($raw) && trim($raw) !== '') ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? $decoded : [];
    }
}
