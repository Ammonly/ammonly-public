<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\ModuleAccessLevel;
use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Access\Infrastructure\Repository\SqlAccessMatrixQueryRepository;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Compiles materialized user access matrix across all modules based on user identity,
 * capability guard evaluation, base access levels, and precalculated ownerships.
 *
 * Fails closed when no repository-backed PermissionGuard is injected.
 *
 * @package App\Core\Access\Application\Service
 */
final readonly class UserAccessMatrixCompiler
{
    private const string DEFAULT_ICON_CLASS = 'bi bi-box';

    private string $tablePrefix;

    /**
     * UserAccessMatrixCompiler constructor.
     */
    public function __construct(
        private PDO $pdo,
        private AccessRepositoryInterface $accessRepo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix: "%s".', $resolved));
        }
        $this->tablePrefix = $tier->prefix();
    }

    /**
     * Compiles complete user access matrix across all active modules.
     *
     * @param int $userId Target user ID.
     * @return array<string, mixed> Materialized user matrix.
     */
    public function getUserAccessMatrix(int $userId): array
    {
        $user = SqlAccessMatrixQueryRepository::findUserForMatrix($this->pdo, $userId, $this->tablePrefix);
        if (!$user) {
            return [
                'user_id'      => $userId,
                'user_display' => 'Unknown',
                'is_superuser' => false,
                'cache_source' => 'acache',
                'modules'      => [],
            ];
        }

        $userAccessId = isset($user['access_id']) && (int) $user['access_id'] > 0
            ? (int) $user['access_id']
            : null;
        $userProfileId = isset($user['profile_id']) && (int) $user['profile_id'] > 0
            ? (int) $user['profile_id']
            : null;
        $subjectContext = new PermissionContext(
            actorUserId: $userId,
            actorIp: '127.0.0.1',
            isSuperuser: (bool) ($user['is_superuser'] ?? 0),
            ownerScopeEnabled: false,
            actorProfileId: $userProfileId,
            actorAccessId: $userAccessId,
        );
        $hasUnrestrictedRole = $this->permissionGuard !== null
            && $this->permissionGuard->canTool($subjectContext, 'unrestricted_matrix');
        $displayName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
        if ($displayName === '') {
            $displayName = (string) $user['username'];
        }

        $userOwners = SqlAccessMatrixQueryRepository::fetchUserOwnersMap($this->pdo, $userId, $this->tablePrefix);
        $levels = $userAccessId !== null
            ? $this->accessRepo->getAllModuleLevels($userAccessId)
            : $this->accessRepo->getAllModuleLevels();
        $moduleRows = SqlAccessMatrixQueryRepository::fetchActiveModulesForUserMatrix($this->pdo, $this->tablePrefix);

        $modules = [];
        foreach ($moduleRows as $row) {
            $name = (string) $row['name'];
            $level = $levels[$name] ?? ModuleAccessLevel::PRIVATE;
            $owners = $userOwners[$name] ?? [];
            $modules[] = $this->compileUserModuleRow($row, $level, $owners, $hasUnrestrictedRole);
        }

        return [
            'user_id'      => $userId,
            'username'     => (string) $user['username'],
            'user_display' => $displayName,
            'is_superuser' => $hasUnrestrictedRole,
            'cache_source' => 'acache (materialized permissions cache)',
            'modules'      => $modules,
        ];
    }

    /**
     * @param array<string, mixed>       $row
     * @param list<array<string, mixed>> $owners
     * @return array<string, mixed>
     */
    private function compileUserModuleRow(
        array $row,
        ModuleAccessLevel $level,
        array $owners,
        bool $hasUnrestrictedRole
    ): array {
        $name = (string) $row['name'];
        $type = (string) $row['type'];

        if ($hasUnrestrictedRole) {
            return [
                'module_id'    => (int) $row['id'],
                'module_name'  => $name,
                'label'        => (string) $row['label'],
                'type'         => $type,
                'is_crud'      => $type === 'crud',
                'icon_class'   => (string) ($row['icon_class'] ?? self::DEFAULT_ICON_CLASS),
                'base_level'   => $level->value,
                'level_label'  => $level->label(),
                'can_read'     => true,
                'can_create'   => true,
                'can_edit'     => true,
                'can_delete'   => true,
                'scope_label'  => 'Full Access (Superadministrator)',
                'has_own'      => true,
                'has_struct'   => true,
                'shared_count' => 0,
            ];
        }

        return $this->resolveStandardUserModuleRow($row, $level, $owners, $type);
    }

    /**
     * @param array<string, mixed>       $row
     * @param list<array<string, mixed>> $owners
     * @return array<string, mixed>
     */
    private function resolveStandardUserModuleRow(
        array $row,
        ModuleAccessLevel $level,
        array $owners,
        string $type
    ): array {
        $allowedOwners = array_values(array_filter(
            $owners,
            static fn(array $o): bool => (int) ($o['is_deny'] ?? 0) === 0
                && (
                    (int) ($o['can_read'] ?? 0) === 1
                    || (int) ($o['can_edit'] ?? 0) === 1
                    || (int) ($o['can_delete'] ?? 0) === 1
                )
        ));

        $canRead = $level->allowsPublicRead();
        $canEdit = $level->allowsPublicEdit();
        $canDelete = $level->allowsPublicDelete();
        $canCreate = $level->isPublic() || $allowedOwners !== [];
        $hasOwn = false;
        $hasStruct = false;
        $sharedCount = 0;

        foreach ($allowedOwners as $o) {
            $canRead = $canRead || ((int) ($o['can_read'] ?? 0) === 1);
            $canEdit = $canEdit || ((int) ($o['can_edit'] ?? 0) === 1);
            $canDelete = $canDelete || ((int) ($o['can_delete'] ?? 0) === 1);

            $oType = (string) ($o['owner_type'] ?? '');
            if ($oType === 'user') {
                $hasOwn = true;
            } elseif ($oType === 'structure') {
                $hasStruct = true;
            } else {
                $sharedCount++;
            }
        }

        return [
            'module_id'    => (int) $row['id'],
            'module_name'  => (string) $row['name'],
            'label'        => (string) $row['label'],
            'type'         => $type,
            'is_crud'      => $type === 'crud',
            'icon_class'   => (string) ($row['icon_class'] ?? self::DEFAULT_ICON_CLASS),
            'base_level'   => $level->value,
            'level_label'  => $level->label(),
            'can_read'     => $canRead,
            'can_create'   => $canCreate,
            'can_edit'     => $canEdit,
            'can_delete'   => $canDelete,
            'scope_label'  => $this->buildScopeDescription($level, $hasOwn, $hasStruct, $sharedCount),
            'has_own'      => $hasOwn,
            'has_struct'   => $hasStruct,
            'shared_count' => $sharedCount,
        ];
    }

    private function buildScopeDescription(
        ModuleAccessLevel $level,
        bool $hasOwn,
        bool $hasStruct,
        int $sharedCount
    ): string {
        $publicDesc = match ($level) {
            ModuleAccessLevel::PUBLIC_DELETE => 'Public (Read, Edit, Delete)',
            ModuleAccessLevel::PUBLIC_EDIT   => 'Public (Read and Edit)',
            ModuleAccessLevel::PUBLIC_READ   => 'Public (Read Only)',
            default                          => null,
        };
        if ($publicDesc !== null) {
            return $publicDesc;
        }

        $parts = [];
        if ($hasOwn) {
            $parts[] = 'Own records';
        }
        if ($hasStruct) {
            $parts[] = 'Department / Structure';
        }
        if ($sharedCount > 0) {
            $parts[] = 'Shared (' . $sharedCount . ')';
        }

        return $parts === [] ? 'No access permissions' : implode(' + ', $parts);
    }
}
