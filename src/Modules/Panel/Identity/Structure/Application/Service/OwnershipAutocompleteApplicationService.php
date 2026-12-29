<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\Identity\Structure\Domain\Model\StructureNode;
use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use InvalidArgumentException;

/**
 * Application service resolving scoped user and structure ownership autocomplete options.
 *
 * @package App\Modules\Panel\Identity\Structure\Application\Service
 */
final readonly class OwnershipAutocompleteApplicationService
{
    private const int TIER_HELPDESK = 2;

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private StructureRepositoryInterface $structureRepository,
    ) {
    }

    public static function fromControllerArgs(
        object $userSource,
        ?object $structureSource = null,
    ): self {
        if ($userSource instanceof self) {
            return $userSource;
        }
        if (!$userSource instanceof UserRepositoryInterface
            || !$structureSource instanceof StructureRepositoryInterface
        ) {
            throw new InvalidArgumentException('Valid user and structure repositories are required.');
        }

        return new self($userSource, $structureSource);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function searchOptions(
        string $query,
        int $limit,
        bool $canViewUsers,
        bool $canViewStructure,
        PermissionContext $context,
        PermissionGuard $permissionGuard,
    ): array {
        $results = $canViewUsers ? $this->collectScopedUserOptions($query, $limit, $context, $permissionGuard) : [];
        if ($canViewStructure) {
            foreach ($this->collectScopedStructureOptions($query, $context, $permissionGuard) as $structOption) {
                $results[] = $structOption;
            }
        }

        return $results;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectScopedUserOptions(
        string $query,
        int $limit,
        PermissionContext $context,
        PermissionGuard $permissionGuard,
    ): array {
        $options = [];
        foreach ($this->userRepository->searchAutocomplete($query, $limit) as $user) {
            if ($this->isUserVisibleInActorScope($user, $context, $permissionGuard)) {
                $options[] = $this->formatUserOption($user);
            }
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function isUserVisibleInActorScope(
        array $user,
        PermissionContext $context,
        PermissionGuard $permissionGuard,
    ): bool {
        $candidateId = (int) ($user['id'] ?? 0);
        if ($candidateId === $context->actorUserId || $permissionGuard->canTool($context, 'system_console')) {
            return true;
        }

        $isIsolatedHelpdesk = $context->actorTierId === self::TIER_HELPDESK
            && !$permissionGuard->canView($context, 'structure');
        if ($isIsolatedHelpdesk) {
            $actorCompanyId = $context->actorCompanyId ?? 0;

            return $actorCompanyId > 0 && $this->resolveCandidateCompanyId($user, $candidateId) === $actorCompanyId;
        }

        $hasCompanyScope = $context->ownerScopeEnabled
            && $context->actorCompanyId !== null
            && $context->actorCompanyId > 0;
        $userCompanyId = isset($user['company_id']) ? (int) $user['company_id'] : 0;

        return !$hasCompanyScope || $userCompanyId === 0 || $userCompanyId === $context->actorCompanyId;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function resolveCandidateCompanyId(array $user, int $candidateId): int
    {
        if (array_key_exists('company_id', $user)) {
            return (int) ($user['company_id'] ?? 0);
        }
        if ($candidateId <= 0) {
            return 0;
        }
        $profile = $this->userRepository->getUserProfile($candidateId);

        return is_array($profile) ? (int) ($profile['company_id'] ?? 0) : 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectScopedStructureOptions(
        string $query,
        PermissionContext $context,
        PermissionGuard $permissionGuard,
    ): array {
        if ($context->actorTierId === self::TIER_HELPDESK && !$permissionGuard->canView($context, 'structure')) {
            return [];
        }

        $options = [];
        $queryLower = mb_strtolower($query);
        $restrictNodes = $context->ownerScopeEnabled && !$permissionGuard->canTool($context, 'system_console');

        foreach ($this->structureRepository->findAllActive() as $node) {
            if ($restrictNodes && !in_array($node->getId(), $context->actorStructureIds, true)) {
                continue;
            }
            $option = $this->formatStructureOption($node, $queryLower);
            if ($option !== null) {
                $options[] = $option;
            }
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function formatUserOption(array $user): array
    {
        $fullName = !empty($user['first_name']) || !empty($user['last_name'])
            ? trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''))
            : ($user['username'] ?? '');

        $display = $fullName !== '' && $fullName !== ($user['username'] ?? '')
            ? sprintf('%s (%s)', $user['username'], $fullName)
            : ($user['username'] ?? ('User #' . $user['id']));

        return [
            'id'         => (string) $user['id'],
            'value'      => (string) $user['id'],
            'username'   => $display,
            'label'      => $display,
            'email'      => (string) ($user['email'] ?? ''),
            'group'      => 'Users',
            'owner_type' => 'user',
            'disabled'   => false,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function formatStructureOption(StructureNode $node, string $queryLower): ?array
    {
        $name = $node->getName();
        if ($queryLower !== '' && !str_contains(mb_strtolower($name), $queryLower)) {
            return null;
        }

        $hasUsers = $node->hasAssignedUsers();
        $usersCount = $node->getAssignedUsersCount();
        $usersPreview = implode(', ', array_slice($node->getAssignedUserNames(), 0, 3));
        if ($usersCount > 3) {
            $usersPreview .= sprintf(' (+%d)', $usersCount - 3);
        }

        $label = $hasUsers
            ? sprintf('%s (%d users: %s)', $name, $usersCount, $usersPreview)
            : $name . ' (No assigned users)';

        return [
            'id'            => 'struct_' . $node->getId(),
            'value'         => 'struct_' . $node->getId(),
            'username'      => $name,
            'label'         => $label,
            'group'         => $node->getStructureType()->label(),
            'owner_type'    => 'structure',
            'structure_id'  => $node->getId(),
            'users_count'   => $usersCount,
            'users_preview' => $usersPreview,
            'disabled'      => !$hasUsers,
        ];
    }
}
