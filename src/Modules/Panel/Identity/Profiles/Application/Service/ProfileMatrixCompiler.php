<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Domain\Model\ProfileModulePermission;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMetadataQueryRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfileMetadataQueryRepository;
use PDO;

/**
 * Compiles hierarchical permission matrices for profiles and users with bounded LRU and APCu caching.
 */
final class ProfileMatrixCompiler implements ResettableCacheInterface
{
    private const int MAX_COMPILED_MATRICES = 16;
    private const int APCU_TTL_SECONDS = 300;
    private const string APCU_EPOCH_KEY = 'ammonly_profile_matrix_epoch_v1';

    /** @var array<string, array<string, mixed>> */
    private static array $compiledMatrixCache = [];
    /** @var array<string, list<array<string, mixed>>> */
    private static array $compiledFullAccessMatrix = [];
    private static int $localEpoch = 1;

    private ProfileMetadataQueryRepositoryInterface $queryRepo;
    private ProfileMetadataFieldBatchLoader $batchLoader;
    private PermissionGuard $permissionGuard;
    private bool $canShareAcrossWorkers;

    public function __construct(
        private readonly ProfilePermissionRepositoryInterface $profileRepo,
        private readonly MetadataRepositoryInterface $metadata,
        PDO|ProfileMetadataQueryRepositoryInterface|null $pdo = null,
        ?ProfileMetadataFieldBatchLoader $batchLoader = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->queryRepo = $pdo instanceof ProfileMetadataQueryRepositoryInterface
            ? $pdo
            : new SqlProfileMetadataQueryRepository($pdo);
        $this->batchLoader = $batchLoader ?? new ProfileMetadataFieldBatchLoader($this->metadata, $this->queryRepo);
        $this->permissionGuard = $permissionGuard ?? new PermissionGuard(profileRepo: $this->profileRepo);
        $this->canShareAcrossWorkers = $pdo instanceof PDO
            && (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public static function clearCompiledMatrixCache(): void
    {
        self::$compiledMatrixCache = [];
        self::$compiledFullAccessMatrix = [];
        ++self::$localEpoch;
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
            $cur = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
            apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
        }
    }

    public static function resetMemoryState(): void
    {
        self::clearCompiledMatrixCache();
    }

    /** @return array<string, mixed> */
    public function buildPermissionMatrix(int $profileId, ?string $scope = null): array
    {
        $suffix = $profileId . '_' . ($scope ?? 'auto');
        $cacheKey = $this->resolveRuntimeCacheSeed() . ':' . $suffix;
        $cached = BoundedLruMap::get(self::$compiledMatrixCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $apcuHit = $this->readApcuMatrix($suffix);
        if ($apcuHit !== null) {
            BoundedLruMap::put(
                self::$compiledMatrixCache, $cacheKey, $apcuHit, self::MAX_COMPILED_MATRICES, self::class
            );

            return $apcuHit;
        }

        $profile = $profileId > 0 ? $this->profileRepo->getProfile($profileId) : null;
        $targetScope = $scope ?? ($profile !== null ? $profile->appProfile : 'all');
        $modules = $this->metadata->findAllActiveModules();
        $modulePerms = $profileId > 0 ? $this->profileRepo->getModulePermissions($profileId) : [];
        $fieldPerms = $profileId > 0 ? $this->profileRepo->getFieldPermissions($profileId) : [];
        $actionPerms = $profileId > 0 ? $this->profileRepo->getActionPermissions($profileId) : [];
        $actionMfa = ($profileId > 0 && $this->profileRepo instanceof ProfileMfaPermissionRepositoryInterface)
            ? $this->profileRepo->getActionMfaRequirements($profileId)
            : [];
        $allActions = $this->batchLoader->fetchRegisteredActions();
        $lookup = [
            'module_perms' => $modulePerms,
            'batch_fields' => $this->batchLoader->fetchAllFieldsGroupedByModule(),
            'field_perms'  => $fieldPerms,
            'all_actions'  => $allActions,
            'action_perms' => $actionPerms,
            'action_mfa'   => $actionMfa,
        ];
        $matrix = [];
        $seen = [];
        foreach ($modules as $module) {
            if (!isset($seen[$module->id]) && $this->isModuleInScope($module, $targetScope)) {
                $seen[$module->id] = true;
                $matrix[] = $this->buildModuleMatrixRow($profileId, $module, $lookup);
            }
        }

        $defaultActions = $allActions['default'] ?? [];
        $result = [
            'profile_id' => $profileId, 'profile_name' => $profile !== null ? $profile->name : '',
            'app_profile' => $targetScope, 'modules' => $matrix,
            'webmail_actions' => $this->batchLoader->resolveWebmailActions($defaultActions, $actionPerms, $actionMfa),
            'other_actions' => $this->batchLoader->resolveOtherActions($defaultActions, $actionPerms, $actionMfa),
        ];
        BoundedLruMap::put(self::$compiledMatrixCache, $cacheKey, $result, self::MAX_COMPILED_MATRICES, self::class);
        $this->storeApcuMatrix($suffix, $result);

        return $result;
    }

    /** @return array<string, mixed> */
    public function buildUserPermissionMatrix(int $userId): array
    {
        $userData = $this->queryRepo->findUserSummaryById($userId);
        if (!$userData) {
            return [
                'user_id' => $userId, 'username' => 'unknown', 'user_display' => 'Unknown User',
                'is_superuser' => false, 'profile_id' => null, 'profile_name' => 'No Profile', 'modules' => [],
            ];
        }

        $displayName = trim(($userData['first_name'] ?? '') . ' ' . ($userData['last_name'] ?? ''));
        $displayName = $displayName !== '' ? $displayName : (string) $userData['username'];
        $profileId = isset($userData['profile_id']) ? (int) $userData['profile_id'] : null;
        $userContext = PermissionContext::fromSession($userData, '127.0.0.1');
        $hasFullAccess = $this->permissionGuard->canTool($userContext, 'system_console');
        [$profileName, $matrix] = $this->resolveProfileDetails($profileId, $userContext);

        return [
            'user_id' => $userId, 'username' => (string) $userData['username'], 'user_display' => $displayName,
            'is_superuser' => $hasFullAccess, 'profile_id' => $profileId, 'profile_name' => $profileName,
            'modules' => $matrix,
        ];
    }

    /**
     * @param array<string, mixed> $lookup
     * @return array<string, mixed>
     */
    private function buildModuleMatrixRow(int $profileId, ModuleMetadata $module, array $lookup): array
    {
        $modulePerms = is_array($lookup['module_perms'] ?? null) ? $lookup['module_perms'] : [];
        $batchFields = is_array($lookup['batch_fields'] ?? null) ? $lookup['batch_fields'] : [];
        $fieldPerms = is_array($lookup['field_perms'] ?? null) ? $lookup['field_perms'] : [];
        $allActions = is_array($lookup['all_actions'] ?? null) ? $lookup['all_actions'] : [];
        $actionPerms = is_array($lookup['action_perms'] ?? null) ? $lookup['action_perms'] : [];
        $actionMfa = is_array($lookup['action_mfa'] ?? null) ? $lookup['action_mfa'] : [];
        $moduleName = $module->name;
        $tier = $module->getTier();
        $isWritableModule = $module->type === 'crud' || ($module->type === 'dynamic' && $module->tableName !== '');

        $mPerm = $modulePerms[$moduleName] ?? new ProfileModulePermission(
            profileId: $profileId, moduleName: $moduleName,
            canView: false, canCreate: false, canEdit: false, canDelete: false,
        );
        $fieldItems = $this->batchLoader->resolveModuleFieldItems($moduleName, $module->id, $batchFields, $fieldPerms);
        $tierActions = $allActions[$tier->prefix()] ?? ($allActions['default'] ?? []);
        $moduleActions = $this->batchLoader->resolveModuleActions($module, $tierActions, $actionPerms, $actionMfa);

        return [
            'module_id' => $module->id, 'name' => $moduleName, 'module_name' => $moduleName,
            'label' => $module->label, 'icon' => $module->getIconClass(), 'icon_class' => $module->getIconClass(),
            'type' => $module->type, 'is_crud' => $isWritableModule, 'has_grid' => $module->hasGrid,
            'tier_id' => $tier->tierId(), 'tier' => $tier->value, 'scope' => $tier->value,
            'is_panel' => $tier->isControlPlane(), 'is_crm' => $tier->hasCapability('workspace'),
            'is_workspace' => $tier->hasCapability('workspace'), 'is_cms' => $tier->hasCapability('cms'),
            'is_helpdesk' => $tier->hasCapability('company_isolation'), 'is_shop' => $tier->hasCapability('cms'),
            'is_user' => $tier->hasCapability('workspace'), 'is_admin' => $tier->isControlPlane(),
            'can_view' => $mPerm->canView, 'can_create' => $isWritableModule && $mPerm->canCreate,
            'can_edit' => $isWritableModule && $mPerm->canEdit, 'can_delete' => $isWritableModule && $mPerm->canDelete,
            'mfa_create' => $isWritableModule && $mPerm->mfaCreate, 'mfa_edit' => $isWritableModule && $mPerm->mfaEdit,
            'mfa_delete' => $isWritableModule && $mPerm->mfaDelete, 'fields_count' => count($fieldItems),
            'fields' => $fieldItems, 'actions_count' => count($moduleActions), 'actions' => $moduleActions,
        ];
    }

    /** @return array{0: string, 1: list<array<string, mixed>>} */
    private function resolveProfileDetails(?int $profileId, PermissionContext $userContext): array
    {
        if ($profileId !== null) {
            $profile = $this->profileRepo->getProfile($profileId);
            $profileName = $profile !== null ? $profile->name : 'No Assigned Profile';
            $baseMatrix = $this->buildPermissionMatrix($profileId);

            return [$profileName, $baseMatrix['modules'] ?? []];
        }

        if ($this->permissionGuard->canTool($userContext, 'system_console')) {
            $seed = $this->resolveRuntimeCacheSeed();
            $cached = BoundedLruMap::get(self::$compiledFullAccessMatrix, $seed);
            if (!is_array($cached)) {
                $cached = $this->batchLoader->buildSuperuserMatrix();
                BoundedLruMap::put(self::$compiledFullAccessMatrix, $seed, $cached, 8, self::class);
            }

            return ['Superadministrator (Full Access)', $cached];
        }

        return ['No Assigned Profile', []];
    }

    private function resolveRuntimeCacheSeed(): string
    {
        return self::$localEpoch . ':' . $this->queryRepo->cacheIdentityKey()
            . ':' . spl_object_id($this->profileRepo) . ':' . spl_object_id($this->metadata)
            . ':' . (new TierPrefixResolver())->resolvePrefix();
    }

    /** @return array<string, mixed>|null */
    private function readApcuMatrix(string $suffix): ?array
    {
        $key = $this->resolveApcuKey($suffix);
        if ($key === null || !function_exists('apcu_fetch')) {
            return null;
        }
        $ok = false;
        $val = apcu_fetch($key, $ok);

        return ($ok && is_array($val)) ? $val : null;
    }

    /** @param array<string, mixed> $matrix */
    private function storeApcuMatrix(string $suffix, array $matrix): void
    {
        $key = $this->resolveApcuKey($suffix);
        if ($key !== null && function_exists('apcu_store')) {
            apcu_store($key, $matrix, self::APCU_TTL_SECONDS);
        }
    }

    private function resolveApcuKey(string $suffix): ?string
    {
        if (!$this->canShareAcrossWorkers || PHP_SAPI === 'cli'
            || !function_exists('apcu_enabled') || !apcu_enabled()
        ) {
            return null;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
        $prefix = (new TierPrefixResolver())->resolvePrefix();

        return "ammonly_profile_matrix_v1:{$prefix}:{$epoch}:{$suffix}";
    }

    private function isModuleInScope(ModuleMetadata $module, string $targetScope): bool
    {
        if ($targetScope === 'all') {
            return true;
        }
        $tier = $module->getTier();
        if (ctype_digit($targetScope)) {
            return $tier->tierId() === (int) $targetScope;
        }
        $resolvedTarget = AppTier::tryFromProfile($targetScope);

        return $resolvedTarget !== null && $tier === $resolvedTarget;
    }
}
