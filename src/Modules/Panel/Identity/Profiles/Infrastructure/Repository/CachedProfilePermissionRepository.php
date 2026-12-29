<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Identity\Profiles\Domain\Model\FieldPermissionType;
use App\Modules\Panel\Identity\Profiles\Domain\Model\PermissionProfile;
use App\Modules\Panel\Identity\Profiles\Domain\Model\ProfileModulePermission;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Yiisoft\Cache\CacheInterface;

/**
 * Two-tier (in-memory + Yii3 CacheInterface) Profile Permission Repository Decorator.
 */
final class CachedProfilePermissionRepository implements
    ProfilePermissionRepositoryInterface,
    ProfileMfaPermissionRepositoryInterface,
    RequestMemoryResettableInterface
{
    private const int DEFAULT_TTL = 3600;
    private const int VERSION_TTL = 86400;

    /** @var array<string, PermissionProfile|null> */
    private array $profileCache = [];
    /** @var array<string, array<string, ProfileModulePermission>> */
    private array $modulePermsCache = [];
    /** @var array<string, array<string, FieldPermissionType>> */
    private array $moduleFieldMapCache = [];
    /** @var array<string, FieldPermissionType> */
    private array $fieldPermCache = [];
    /** @var array<string, array<string, bool>> */
    private array $profileActionsCache = [];
    /** @var array<string, array<string, bool>> */
    private array $profileActionMfaCache = [];
    /** @var array<string, bool|null> */
    private array $actionPermCache = [];
    /** @var array<int, string> */
    private array $profileVersionCache = [];

    private readonly string $tierPrefix;
    private readonly ProfilePermissionCacheSerializer $serializer;

    public function __construct(
        private readonly ProfilePermissionRepositoryInterface $inner,
        ?string $tierPrefix = null,
        private readonly ?CacheInterface $cache = null,
        private readonly int $ttl = self::DEFAULT_TTL,
    ) {
        $this->tierPrefix = $tierPrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->serializer = new ProfilePermissionCacheSerializer($this->tierPrefix);
    }

    public function resetRequestMemory(): void
    {
        $this->profileCache = $this->modulePermsCache = $this->moduleFieldMapCache = [];
        $this->fieldPermCache = $this->profileActionsCache = $this->profileActionMfaCache = [];
        $this->actionPermCache = $this->profileVersionCache = [];
    }

    public function getProfile(int $profileId): ?PermissionProfile
    {
        $cacheKey = "{$this->tierPrefix}:{$profileId}";
        if (array_key_exists($cacheKey, $this->profileCache)) {
            return $this->profileCache[$cacheKey];
        }
        if ($this->cache !== null) {
            /** @var mixed $raw */
            $raw = $this->cache->getOrSet(
                $this->serializer->metaKey($profileId),
                fn(): array => $this->serializer->serializeProfile($this->inner->getProfile($profileId)),
                $this->ttl
            );
            if (is_array($raw) && array_key_exists('found', $raw)) {
                return $this->profileCache[$cacheKey] = ($raw['found'] === true && is_array($raw['data'] ?? null))
                    ? $this->serializer->deserializeProfile($raw['data']) : null;
            }
        }
        $profile = $this->inner->getProfile($profileId);
        if ($profile !== null) {
            $this->profileCache[$cacheKey] = $profile;
        }
        return $profile;
    }

    public function getAllProfiles(): array
    {
        return $this->inner->getAllProfiles();
    }

    public function getModulePermissions(int $profileId): array
    {
        $cacheKey = "{$this->tierPrefix}:{$profileId}";
        if (isset($this->modulePermsCache[$cacheKey])) {
            return $this->modulePermsCache[$cacheKey];
        }
        if ($this->cache !== null) {
            /** @var mixed $raw */
            $raw = $this->cache->getOrSet(
                $this->serializer->modulesKey($profileId),
                fn(): array => $this->serializer->serializeModulePermissions(
                    $this->inner->getModulePermissions($profileId)
                ),
                $this->ttl
            );
            if (is_array($raw)) {
                return $this->modulePermsCache[$cacheKey] = $this->serializer->deserializeModulePermissions(
                    $profileId, $raw
                );
            }
        }
        return $this->modulePermsCache[$cacheKey] = $this->inner->getModulePermissions($profileId);
    }

    public function getFieldPermissions(int $profileId, ?string $moduleName = null): array
    {
        return $this->inner->getFieldPermissions($profileId, $moduleName);
    }

    public function getActionPermissions(int $profileId): array
    {
        $cacheKey = "{$this->tierPrefix}:{$profileId}";
        if (isset($this->profileActionsCache[$cacheKey])) {
            return $this->profileActionsCache[$cacheKey];
        }
        if ($this->cache !== null) {
            /** @var mixed $raw */
            $raw = $this->cache->getOrSet(
                $this->serializer->actionsKey($profileId),
                fn(): array => $this->inner->getActionPermissions($profileId),
                $this->ttl
            );
            if (is_array($raw)) {
                /** @var array<string, bool> $normalized */
                $normalized = array_map(static fn(mixed $v): bool => (bool) $v, $raw);
                return $this->profileActionsCache[$cacheKey] = $normalized;
            }
        }
        return $this->profileActionsCache[$cacheKey] = $this->inner->getActionPermissions($profileId);
    }

    public function getActionMfaRequirements(int $profileId): array
    {
        $cacheKey = "{$this->tierPrefix}:{$profileId}";
        if (isset($this->profileActionMfaCache[$cacheKey])) {
            return $this->profileActionMfaCache[$cacheKey];
        }
        $mfa = $this->inner instanceof ProfileMfaPermissionRepositoryInterface
            ? $this->inner->getActionMfaRequirements($profileId)
            : [];

        return $this->profileActionMfaCache[$cacheKey] = $mfa;
    }

    public function requiresMfaForModuleOperation(int $profileId, string $moduleName, string $operation): bool
    {
        $perms = $this->getModulePermissions($profileId);

        return isset($perms[$moduleName]) && $perms[$moduleName]->requiresMfaForOperation($operation);
    }

    public function requiresMfaForAction(int $profileId, string $actionName, ?string $moduleName = null): bool
    {
        $mfa = $this->getActionMfaRequirements($profileId);
        $modKey = ($moduleName !== null && $moduleName !== '') ? $moduleName : 'global';
        $specificKey = "{$modKey}.{$actionName}";
        if (array_key_exists($specificKey, $mfa)) {
            return $mfa[$specificKey];
        }

        return $moduleName !== null && $moduleName !== '' && !empty($mfa["global.{$actionName}"]);
    }

    public function canActionInProfile(int $profileId, string $actionName, ?string $moduleName = null): ?bool
    {
        $modKey = $moduleName ?? '__global__';
        $cacheKey = "{$this->tierPrefix}:{$profileId}:{$modKey}:{$actionName}";
        if (array_key_exists($cacheKey, $this->actionPermCache)) {
            return $this->actionPermCache[$cacheKey];
        }
        if ($this->cache !== null) {
            return $this->actionPermCache[$cacheKey] = $this->resolveActionFromMap(
                $this->getActionPermissions($profileId), $actionName, $moduleName
            );
        }
        return $this->actionPermCache[$cacheKey] = $this->inner->canActionInProfile(
            $profileId, $actionName, $moduleName
        );
    }

    /** @param array<string, bool> $actions */
    private function resolveActionFromMap(array $actions, string $actionName, ?string $moduleName): ?bool
    {
        $effectiveMod = ($moduleName !== null && $moduleName !== '') ? $moduleName : 'global';
        $specificKey = "{$effectiveMod}.{$actionName}";
        if (array_key_exists($specificKey, $actions)) {
            return $actions[$specificKey];
        }
        if ($moduleName !== null && $moduleName !== '' && array_key_exists("global.{$actionName}", $actions)) {
            return $actions["global.{$actionName}"];
        }

        return null;
    }

    public function canViewModule(int $profileId, string $moduleName): bool
    {
        $p = $this->getModulePermissions($profileId);
        return isset($p[$moduleName]) && $p[$moduleName]->canView;
    }

    public function canCreateInModule(int $profileId, string $moduleName): bool
    {
        $p = $this->getModulePermissions($profileId);
        return isset($p[$moduleName]) && $p[$moduleName]->canCreate;
    }

    public function canEditInModule(int $profileId, string $moduleName): bool
    {
        $p = $this->getModulePermissions($profileId);
        return isset($p[$moduleName]) && $p[$moduleName]->canEdit;
    }

    public function canDeleteInModule(int $profileId, string $moduleName): bool
    {
        $p = $this->getModulePermissions($profileId);
        return isset($p[$moduleName]) && $p[$moduleName]->canDelete;
    }

    public function getFieldPermission(int $profileId, string $moduleName, string $fieldKey): FieldPermissionType
    {
        $cacheKey = "{$this->tierPrefix}:{$profileId}:{$moduleName}:{$fieldKey}";
        if (isset($this->fieldPermCache[$cacheKey])) {
            return $this->fieldPermCache[$cacheKey];
        }
        if ($this->cache !== null) {
            return $this->fieldPermCache[$cacheKey] = $this->loadModuleFieldMap($profileId, $moduleName)[$fieldKey]
                ?? FieldPermissionType::HIDE;
        }
        return $this->fieldPermCache[$cacheKey] = $this->inner->getFieldPermission($profileId, $moduleName, $fieldKey);
    }

    public function setModulePermission(
        int $profileId, string $moduleName, bool $canView, bool $canCreate, bool $canEdit, bool $canDelete
    ): void {
        $this->inner->setModulePermission($profileId, $moduleName, $canView, $canCreate, $canEdit, $canDelete);
        $this->invalidateCache($profileId);
    }

    public function setModuleMfaPermissions(
        int $profileId, string $moduleName, bool $mfaCreate, bool $mfaEdit, bool $mfaDelete
    ): void {
        if ($this->inner instanceof ProfileMfaPermissionRepositoryInterface) {
            $this->inner->setModuleMfaPermissions($profileId, $moduleName, $mfaCreate, $mfaEdit, $mfaDelete);
        }
        $this->invalidateCache($profileId);
    }

    public function bulkSetModulePermission(int $profileId, string $action, bool $value): void
    {
        $this->inner->bulkSetModulePermission($profileId, $action, $value);
        $this->invalidateCache($profileId);
    }

    public function setFieldPermission(
        int $profileId, string $moduleName, string $fieldKey, FieldPermissionType $permission
    ): void {
        $this->inner->setFieldPermission($profileId, $moduleName, $fieldKey, $permission);
        unset(
            $this->fieldPermCache["{$this->tierPrefix}:{$profileId}:{$moduleName}:{$fieldKey}"],
            $this->moduleFieldMapCache["{$this->tierPrefix}:{$profileId}:{$moduleName}"]
        );
        $this->cache?->remove($this->fieldsKey($profileId, $moduleName));
    }

    public function setActionPermission(
        int $profileId, string $actionName, ?string $moduleName, bool $isGranted
    ): void {
        $this->inner->setActionPermission($profileId, $actionName, $moduleName, $isGranted);
        $this->invalidateCache($profileId);
    }

    public function setActionMfaPermission(
        int $profileId, string $actionName, ?string $moduleName, bool $requireMfa
    ): void {
        if ($this->inner instanceof ProfileMfaPermissionRepositoryInterface) {
            $this->inner->setActionMfaPermission($profileId, $actionName, $moduleName, $requireMfa);
        }
        $this->invalidateCache($profileId);
    }

    public function bulkSetFieldPermissions(
        int $profileId, string $moduleName, FieldPermissionType $permission
    ): void {
        $this->inner->bulkSetFieldPermissions($profileId, $moduleName, $permission);
        $this->invalidateCache($profileId);
    }

    public function saveMatrix(int $profileId, array $modules, array $fields, array $actions = []): void
    {
        $this->inner->saveMatrix($profileId, $modules, $fields, $actions);
        $this->invalidateCache($profileId);
    }

    public function copyPermissions(int $sourceProfileId, int $targetProfileId): void
    {
        $this->inner->copyPermissions($sourceProfileId, $targetProfileId);
        $this->invalidateCache($targetProfileId);
    }

    /** @inheritDoc */
    public function invalidateCache(int $profileId): void
    {
        $profileKey = "{$this->tierPrefix}:{$profileId}";
        unset(
            $this->profileCache[$profileKey],
            $this->modulePermsCache[$profileKey],
            $this->profileActionsCache[$profileKey],
            $this->profileActionMfaCache[$profileKey],
            $this->profileVersionCache[$profileId]
        );

        $prefix = "{$this->tierPrefix}:{$profileId}:";
        $this->evictPrefixed($this->moduleFieldMapCache, $prefix);
        $this->evictPrefixed($this->fieldPermCache, $prefix);
        $this->evictPrefixed($this->actionPermCache, $prefix);

        if ($this->cache !== null) {
            $this->cache->remove($this->serializer->metaKey($profileId));
            $this->cache->remove($this->serializer->modulesKey($profileId));
            $this->cache->remove($this->serializer->actionsKey($profileId));
            $this->cache->remove($this->serializer->versionKey($profileId));
        }

        $this->inner->invalidateCache($profileId);
    }

    /** @param array<string, mixed> $map */
    private function evictPrefixed(array &$map, string $prefix): void
    {
        foreach (array_keys($map) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($map[$key]);
            }
        }
    }

    /** @return array<string, FieldPermissionType> */
    private function loadModuleFieldMap(int $profileId, string $moduleName): array
    {
        $memKey = "{$this->tierPrefix}:{$profileId}:{$moduleName}";
        if (isset($this->moduleFieldMapCache[$memKey])) {
            return $this->moduleFieldMapCache[$memKey];
        }

        /** @var mixed $raw */
        $raw = $this->cache?->getOrSet(
            $this->fieldsKey($profileId, $moduleName),
            fn(): array => $this->serializer->serializeFieldPermissions(
                $this->inner->getFieldPermissions($profileId, $moduleName)
            ),
            $this->ttl
        );

        return $this->moduleFieldMapCache[$memKey] = $this->serializer->deserializeFieldPermissions($raw);
    }

    private function fieldsKey(int $profileId, string $moduleName): string
    {
        if (!isset($this->profileVersionCache[$profileId])) {
            /** @var mixed $ver */
            $ver = $this->cache?->getOrSet(
                $this->serializer->versionKey($profileId),
                static fn(): string => (string) hrtime(true),
                self::VERSION_TTL
            );
            $this->profileVersionCache[$profileId] = is_string($ver) && $ver !== '' ? $ver : '1';
        }

        return $this->serializer->fieldsKey($profileId, $this->profileVersionCache[$profileId], $moduleName);
    }
}
