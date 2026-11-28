<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Structure\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Structure\Domain\Model\StructureNode;
use App\Modules\Structure\Domain\Repository\StructureRepositoryInterface;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Ownership Autocomplete REST API Controller.
 *
 * Exposes `/api/v1/engine/ownership/autocomplete` endpoint returning grouped
 * users and organizational structure nodes for Owner and Co-Owners selection.
 *
 * @package App\Modules\Structure\Presentation\Api
 */
final readonly class OwnershipApiController
{
    use ApiResponseTrait;

    private const int TIER_HELPDESK = 2;
    private const int TIER_SHOP = 4;

    private ?PermissionGuard $permissionGuard;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private UserRepositoryInterface $userRepository,
        private StructureRepositoryInterface $structureRepository,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->permissionGuard = $permissionGuard;
    }

    /**
     * Handles search autocomplete query for owners and co-owners.
     */
    public function autocomplete(
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($context === null || !$context->isAuthenticated()) {
            return $this->jsonStatusResponse(
                $this->responseFactory,
                false,
                'Unauthorized: authentication required.',
                [],
                401
            );
        }
        $canViewUsers = $this->permissionGuard !== null && (
            $this->permissionGuard->canView($context, 'users')
            || $this->permissionGuard->canTool($context, 'system_console')
        );
        $canViewStructure = $this->permissionGuard !== null && (
            $this->permissionGuard->canView($context, 'structure')
            || $this->permissionGuard->canTool($context, 'system_console')
        );
        if (
            $this->permissionGuard === null
            || ($context->actorTierId === self::TIER_SHOP && !$canViewUsers)
            || (!$canViewUsers && !$canViewStructure)
        ) {
            return $this->jsonStatusResponse(
                $this->responseFactory,
                false,
                'Forbidden: insufficient permissions for ownership autocomplete.',
                [],
                403
            );
        }

        $queryParams = $request->getQueryParams();
        $query = trim((string) ($queryParams['q'] ?? ''));
        $limit = max(1, min(100, (int) ($queryParams['limit'] ?? 50)));

        $results = $canViewUsers ? $this->collectScopedUserOptions($query, $limit, $context) : [];
        if ($canViewStructure) {
            foreach ($this->collectScopedStructureOptions($query, $context) as $structOption) {
                $results[] = $structOption;
            }
        }

        return $this->jsonStatusResponse(
            $this->responseFactory,
            true,
            'Ownership options fetched successfully',
            $results
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectScopedUserOptions(string $query, int $limit, PermissionContext $context): array
    {
        $options = [];
        foreach ($this->userRepository->searchAutocomplete($query, $limit) as $user) {
            if ($this->isUserVisibleInActorScope($user, $context)) {
                $options[] = $this->formatUserOption($user);
            }
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function isUserVisibleInActorScope(array $user, PermissionContext $context): bool
    {
        $candidateId = (int) ($user['id'] ?? 0);
        if ($candidateId === $context->actorUserId || $this->permissionGuard->canTool($context, 'system_console')) {
            return true;
        }

        $isIsolatedHelpdesk = $context->actorTierId === self::TIER_HELPDESK
            && !$this->permissionGuard->canView($context, 'structure');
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
    private function collectScopedStructureOptions(string $query, PermissionContext $context): array
    {
        if ($context->actorTierId === self::TIER_HELPDESK && !$this->permissionGuard->canView($context, 'structure')) {
            return [];
        }

        $options = [];
        $queryLower = mb_strtolower($query);
        $restrictNodes = $context->ownerScopeEnabled
            && $this->permissionGuard !== null
            && !$this->permissionGuard->canTool($context, 'system_console');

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
