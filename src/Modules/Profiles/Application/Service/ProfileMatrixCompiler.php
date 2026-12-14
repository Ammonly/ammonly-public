<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Profiles\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Profiles\Domain\Model\ProfileModulePermission;
use App\Modules\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Exception;
use PDO;

/**
 * Compiles hierarchical permission matrices for profiles and users.
 */
final class ProfileMatrixCompiler implements ResettableCacheInterface
{
    private const int MAX_COMPILED_MATRICES = 16;

    /** @var array<string, array<string, mixed>> */
    private static array $compiledMatrixCache = [];

    /** @var array<string, list<array<string, mixed>>> */
    private static array $compiledFullAccessMatrix = [];

    private ProfileMetadataFieldBatchLoader $batchLoader;
    private PermissionGuard $permissionGuard;

    public function __construct(
        private readonly ProfilePermissionRepositoryInterface $profileRepo,
        private readonly MetadataRepositoryInterface $metadata,
        private readonly ?PDO $pdo = null,
        ?ProfileMetadataFieldBatchLoader $batchLoader = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->batchLoader = $batchLoader ?? new ProfileMetadataFieldBatchLoader($this->metadata, $this->pdo);
        $this->permissionGuard = $permissionGuard ?? new PermissionGuard(profileRepo: $this->profileRepo);
    }

    public static function clearCompiledMatrixCache(): void
    {
        self::$compiledMatrixCache = [];
        self::$compiledFullAccessMatrix = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCompiledMatrixCache();
    }

    /** @return array<string, mixed> */
    public function buildPermissionMatrix(int $profileId, ?string $scope = null): array
    {
        $cacheKey = $this->resolveRuntimeCacheSeed() . ':' . $profileId . '_' . ($scope ?? 'auto');
        $cached = BoundedLruMap::get(self::$compiledMatrixCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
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
        $batchFields = $this->batchLoader->fetchAllFieldsGroupedByModule();

        $lookup = [
            'module_perms' => $modulePerms,
            'batch_fields' => $batchFields,
            'field_perms'  => $fieldPerms,
            'all_actions'  => $allActions,
            'action_perms' => $actionPerms,
            'action_mfa'   => $actionMfa,
        ];
        $matrix = [];
        $seen = [];
        foreach ($modules as $module) {
            if (isset($seen[$module->id]) || !$this->isModuleInScope($module, $targetScope)) {
                continue;
            }
            $seen[$module->id] = true;
            $matrix[] = $this->buildModuleMatrixRow($profileId, $module, $lookup);
        }

        $defaultActions = $allActions['default'] ?? [];
        $result = [
            'profile_id' => $profileId, 'profile_name' => $profile !== null ? $profile->name : '',
            'app_profile' => $targetScope, 'modules' => $matrix,
            'webmail_actions' => $this->resolveWebmailActions($defaultActions, $actionPerms, $actionMfa),
            'other_actions' => $this->resolveOtherActions($defaultActions, $actionPerms, $actionMfa),
        ];
        BoundedLruMap::put(self::$compiledMatrixCache, $cacheKey, $result, self::MAX_COMPILED_MATRICES, self::class);

        return $result;
    }

    /** @return array<string, mixed> */
    public function buildUserPermissionMatrix(int $userId): array
    {
        $userData = $this->fetchUserData($userId);
        if (!$userData) {
            return [
                'user_id' => $userId, 'username' => 'unknown', 'user_display' => 'Unknown User',
                'is_superuser' => false, 'profile_id' => null, 'profile_name' => 'No Profile', 'modules' => [],
            ];
        }

        $displayName = trim(($userData['first_name'] ?? '') . ' ' . ($userData['last_name'] ?? ''));
        if ($displayName === '') {
            $displayName = (string) $userData['username'];
        }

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
        $isCrud = ($module->type === 'crud');
        $isWritableModule = $isCrud || ($module->type === 'dynamic' && $module->tableName !== '');

        $mPerm = $modulePerms[$moduleName] ?? new ProfileModulePermission(
            profileId: $profileId,
            moduleName: $moduleName,
            canView: false,
            canCreate: false,
            canEdit: false,
            canDelete: false,
        );

        $fieldItems = $this->batchLoader->resolveModuleFieldItems($moduleName, $module->id, $batchFields, $fieldPerms);

        $tierActions = $allActions[$tier->prefix()] ?? ($allActions['default'] ?? []);
        $moduleActions = $this->resolveModuleActions($module, $tierActions, $actionPerms, $actionMfa);

        return [
            'module_id' => $module->id, 'name' => $moduleName, 'module_name' => $moduleName,
            'label' => $module->label, 'icon' => $module->getIconClass(), 'icon_class' => $module->getIconClass(),
            'type' => $module->type, 'is_crud' => $isWritableModule, 'has_grid' => $module->hasGrid,
            'tier_id' => $tier->tierId(), 'tier' => $tier->value, 'scope' => $tier->value,
            'is_panel' => $tier->isControlPlane(), 'is_crm' => $tier->hasCapability('crm'),
            'is_helpdesk' => $tier->hasCapability('helpdesk'), 'is_shop' => $tier->isStorefront(),
            'is_user' => $tier->hasCapability('crm'), 'is_admin' => $tier->isControlPlane(),
            'can_view' => $mPerm->canView, 'can_create' => $isWritableModule && $mPerm->canCreate,
            'can_edit' => $isWritableModule && $mPerm->canEdit, 'can_delete' => $isWritableModule && $mPerm->canDelete,
            'mfa_create' => $isWritableModule && $mPerm->mfaCreate, 'mfa_edit' => $isWritableModule && $mPerm->mfaEdit,
            'mfa_delete' => $isWritableModule && $mPerm->mfaDelete, 'fields_count' => count($fieldItems),
            'fields' => $fieldItems, 'actions_count' => count($moduleActions), 'actions' => $moduleActions,
        ];
    }

    /**
     * @param list<array<string, mixed>> $allActions
     * @param array<string, bool>        $actionPerms
     * @param array<string, bool>        $actionMfa
     * @return list<array<string, mixed>>
     */
    private function resolveModuleActions(
        ModuleMetadata $module,
        array $allActions,
        array $actionPerms,
        array $actionMfa = [],
    ): array {
        $items = [];
        $moduleName = $module->name;
        $isCrud = $module->type === 'crud';
        foreach ($allActions as $act) {
            $category = (string) ($act['category'] ?? '');
            $targetType = (string) ($act['target_type'] ?? '');
            if ($category === 'system' || $category === 'webmail' || $targetType === 'global') {
                continue;
            }
            $explicit = $this->isExplicitlyBoundToModule($act, $module->id);
            if (($category === 'grid_widget' && !$module->hasGrid)
                || (!$isCrud && $category !== 'grid_widget' && !$explicit)
                || !$this->actionAppliesToModule($act, $module->id)
            ) {
                continue;
            }

            $name = (string) ($act['name'] ?? '');
            $permitted = $actionPerms["{$moduleName}.{$name}"] ?? ($actionPerms["global.{$name}"] ?? false);
            $reqMfa = $actionMfa["{$moduleName}.{$name}"] ?? ($actionMfa["global.{$name}"] ?? false);
            $items[] = [
                'name' => $name, 'action_name' => $name, 'label' => (string) ($act['label'] ?? $name),
                'category' => $category,
                'icon_class' => (string) ($act['icon_class'] ?? 'bi bi-lightning'),
                'is_permitted' => $permitted, 'is_granted' => $permitted, 'require_mfa' => $reqMfa,
            ];
        }

        return $items;
    }

    /** @param array<string, mixed> $act */
    private function actionAppliesToModule(array $act, int $moduleId): bool
    {
        $actModId = isset($act['module_id']) && $act['module_id'] !== '' ? (int) $act['module_id'] : null;
        $targets = $this->parseTargetModuleIds($act['target_module_ids'] ?? null);

        return ($actModId === null && $targets === [])
            || $actModId === $moduleId
            || in_array($moduleId, $targets, true);
    }

    /** @param array<string, mixed> $act */
    private function isExplicitlyBoundToModule(array $act, int $moduleId): bool
    {
        $actModId = isset($act['module_id']) && $act['module_id'] !== '' ? (int) $act['module_id'] : null;
        $targets = $this->parseTargetModuleIds($act['target_module_ids'] ?? null);

        return $actModId === $moduleId || in_array($moduleId, $targets, true);
    }

    /** @return list<int> */
    private function parseTargetModuleIds(mixed $rawTargets): array
    {
        $decoded = is_string($rawTargets) && trim($rawTargets) !== '' ? json_decode($rawTargets, true) : $rawTargets;

        return is_array($decoded)
            ? array_values(array_filter(array_map('intval', $decoded), static fn(int $id): bool => $id > 0))
            : [];
    }

    /**
     * @param list<array<string, mixed>> $allActions
     * @param array<string, bool>        $actionPerms
     * @param array<string, bool>        $actionMfa
     * @return list<array<string, mixed>>
     */
    private function resolveWebmailActions(array $allActions, array $actionPerms, array $actionMfa = []): array
    {
        $items = [];
        foreach ($allActions as $act) {
            $cat = (string) ($act['category'] ?? '');
            $name = (string) ($act['name'] ?? '');
            if ($name === '' || ($cat !== 'webmail' && !str_starts_with($name, 'webmail_'))) {
                continue;
            }

            $permitted = $actionPerms["global.{$name}"] ?? ($actionPerms["webmail.{$name}"] ?? false);
            $reqMfa = $actionMfa["global.{$name}"] ?? ($actionMfa["webmail.{$name}"] ?? false);
            $items[] = [
                'name' => $name, 'action_name' => $name, 'label' => (string) ($act['label'] ?? $name),
                'category' => 'webmail', 'icon_class' => (string) ($act['icon_class'] ?? 'bi bi-envelope-at'),
                'is_permitted' => $permitted, 'is_granted' => $permitted, 'require_mfa' => $reqMfa,
            ];
        }

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $allActions
     * @param array<string, bool>        $actionPerms
     * @param array<string, bool>        $actionMfa
     * @return list<array<string, mixed>>
     */
    private function resolveOtherActions(array $allActions, array $actionPerms, array $actionMfa = []): array
    {
        $items = [];
        foreach ($allActions as $act) {
            $cat = (string) ($act['category'] ?? '');
            $name = (string) ($act['name'] ?? '');
            if (
                $name === ''
                || $cat === 'webmail'
                || str_starts_with($name, 'webmail_')
                || ($cat !== 'system' && ($act['target_type'] ?? '') !== 'global')
            ) {
                continue;
            }

            $permitted = $actionPerms["global.{$name}"] ?? false;
            $reqMfa = $actionMfa["global.{$name}"] ?? false;
            $items[] = [
                'name' => $name, 'action_name' => $name, 'label' => (string) ($act['label'] ?? $name),
                'category' => 'system', 'icon_class' => (string) ($act['icon_class'] ?? 'bi bi-gear'),
                'is_permitted' => $permitted, 'is_granted' => $permitted, 'require_mfa' => $reqMfa,
            ];
        }

        return $items;
    }

    /** @return array<string, mixed>|null */
    private function fetchUserData(int $userId): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        $quotedTable = SqlIdentifierValidator::quote((new TierPrefixResolver())->resolveTier()->usersTable());
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `username`, `first_name`, `last_name`, `is_superuser`, `profile_id` '
                . "FROM {$quotedTable} WHERE `id` = :uid LIMIT 1"
            );
            $stmt->execute([':uid' => $userId]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($userData) ? $userData : null;
        } catch (Exception $e) {
            error_log($e->getMessage());
            return null;
        }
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
        $pdoId = $this->pdo !== null ? (string) spl_object_id($this->pdo) : 'nopdo';
        return $pdoId . ':' . spl_object_id($this->profileRepo) . ':' . spl_object_id($this->metadata)
            . ':' . (new TierPrefixResolver())->resolvePrefix();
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
