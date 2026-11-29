<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Application\Service\AccessManagerServiceInterface;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Security\Middleware\ScopeResolverMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Structure\Domain\Repository\StructureRepositoryInterface;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * Access Management Web Controller.
 *
 * Renders full interactive management console for module permissions matrix and sharing rules
 * with fail-close CBAC and 4-tier CrossTierBoundaryGuard enforcement.
 *
 * @package App\Core\Access\Presentation\Web
 */
final readonly class AccessWebController
{
    public function __construct(
        private AccessManagerServiceInterface $accessManager,
        private InstanceContextManagerInterface $instanceManager,
        private StructureRepositoryInterface $structureRepo,
        private UserRepositoryInterface $userRepo,
        private PermissionContextFactory $contextFactory,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?PermissionGuard $permissionGuard = null
    ) {
    }

    /**
     * Renders main Access Management matrix dashboard.
     */
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->contextFactory->createFromRequest($request);
        if (!$this->canViewAccess($context)) {
            return $this->forbiddenResponse();
        }

        $scope = $this->resolveAuthorizedScope($request, $context);
        if ($scope === null) {
            return $this->forbiddenResponse();
        }

        $html = $this->twig->render('@Security/index.twig', [
            'matrix'     => $this->accessManager->getModuleMatrix($scope),
            'structures' => $this->structureRepo->findAllActive(),
            'users'      => $this->resolveUsersForScope($scope),
            'context'    => $context,
            'scope'      => $scope,
            'is_remote'  => $this->instanceManager->isRemote(),
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Renders HTMX partial drawer for module rules.
     */
    public function rulesDrawer(ServerRequestInterface $request, string $moduleName): ResponseInterface
    {
        $context = $this->contextFactory->createFromRequest($request);
        if (!$this->canViewAccess($context)) {
            return $this->forbiddenResponse();
        }

        $scope = $this->resolveAuthorizedScope($request, $context);
        if ($scope === null) {
            return $this->forbiddenResponse();
        }

        $params = $request->getQueryParams();
        $rules = $this->accessManager->getModuleRules($moduleName, $scope);
        $accessId = !empty($params['access_id']) ? (int) $params['access_id'] : null;
        if ($accessId !== null && $accessId > 0) {
            $rules = array_values(array_filter(
                $rules,
                static fn(array $r): bool => !isset($r['access_id']) || (int) $r['access_id'] === $accessId
            ));
        }

        $matrix = $this->accessManager->getModuleMatrix($scope);
        $isCrud = true;
        foreach ($matrix as $mod) {
            if (($mod['name'] ?? '') === $moduleName) {
                $isCrud = (bool) ($mod['is_crud'] ?? true);
                break;
            }
        }

        $html = $this->twig->render('@Security/partials/rules_drawer.twig', [
            'module_name' => $moduleName,
            'access_id'   => $accessId ?? 1,
            'rules'       => $rules,
            'structures'  => $this->structureRepo->findAllActive(),
            'users'       => $this->resolveUsersForScope($scope),
            'is_remote'   => $this->instanceManager->isRemote(),
            'is_crud'     => $isCrud,
            'scope'       => $scope,
        ]);

        return $this->htmlResponse($html);
    }

    private function canViewAccess(PermissionContext $context): bool
    {
        return $this->permissionGuard !== null
            && ($this->permissionGuard->canView($context, 'matrix', 'access')
                || $this->permissionGuard->canView($context, 'access'));
    }

    private function resolveAuthorizedScope(ServerRequestInterface $request, PermissionContext $context): ?string
    {
        $params = $request->getQueryParams();
        $queryScope = isset($params['scope']) && is_string($params['scope']) ? trim($params['scope']) : '';
        $attrScope = $request->getAttribute(ScopeResolverMiddleware::REQUEST_ATTRIBUTE);
        $fallbackScope = is_string($attrScope) && trim($attrScope) !== '' ? trim($attrScope) : null;
        $requestedScope = $queryScope !== '' ? $queryScope : $fallbackScope;

        try {
            $safeScope = CrossTierBoundaryGuard::assertAndResolveLevel($requestedScope, $context);
        } catch (PermissionDeniedException) {
            return null;
        }

        return ($safeScope === null || $safeScope === '') ? AppTier::panel()->value : $safeScope;
    }

    /**
     * Resolves tier-scoped users list without ever falling back to Panel users on non-Panel failure.
     *
     * @return list<array<string, mixed>>
     */
    private function resolveUsersForScope(string $scope): array
    {
        $tier = AppTier::fromProfile($scope);
        if (!$tier->isPanel()) {
            return $this->resolveNonPanelUsers($tier);
        }

        return $this->userRepo->searchAutocomplete('', 1000);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resolveNonPanelUsers(AppTier $tier): array
    {
        if (!method_exists($this->userRepo, 'forPrefix')) {
            return [];
        }

        try {
            return array_values($this->userRepo->forPrefix($tier->prefix())->searchAutocomplete('', 1000));
        } catch (Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }

    private function forbiddenResponse(): ResponseInterface
    {
        $resp = $this->responseFactory->createResponse(403);
        $resp->getBody()->write('Forbidden');

        return $resp;
    }

    private function htmlResponse(string $html): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }
}
