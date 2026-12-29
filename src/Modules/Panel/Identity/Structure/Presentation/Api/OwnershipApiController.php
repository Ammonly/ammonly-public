<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\Identity\Structure\Application\Service\OwnershipAutocompleteApplicationService;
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
 * @package App\Modules\Panel\Identity\Structure\Presentation\Api
 */
final readonly class OwnershipApiController
{
    use ApiResponseTrait;

    private const int TIER_SHOP = 4;

    private OwnershipAutocompleteApplicationService $autocompleteService;
    private ?PermissionGuard $permissionGuard;

    /**
     * @param OwnershipAutocompleteApplicationService|object $userRepository
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        object $userRepository,
        ?object $structureRepository = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->autocompleteService = OwnershipAutocompleteApplicationService::fromControllerArgs(
            $userRepository,
            $structureRepository
        );
        $this->permissionGuard = $permissionGuard;
    }

    /**
     * Handles search autocomplete query for owners and co-owners.
     */
    public function autocomplete(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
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
        $results = $this->autocompleteService->searchOptions(
            $query,
            $limit,
            $canViewUsers,
            $canViewStructure,
            $context,
            $this->permissionGuard
        );

        return $this->jsonStatusResponse(
            $this->responseFactory,
            true,
            'Ownership options fetched successfully',
            $results
        );
    }
}
