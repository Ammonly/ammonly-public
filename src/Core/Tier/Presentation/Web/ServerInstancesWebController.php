<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Web Controller serving the architectural tier instances and cluster topology overview.
 *
 * @package App\Core\Tier\Presentation\Web
 */
final readonly class ServerInstancesWebController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';
    private const string TEXT_CONTENT_TYPE = 'text/plain; charset=UTF-8';

    public function __construct(
        private TierTopologyService $topologyService,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Renders tier instances and remote cluster pairing overview page.
     */
    public function index(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $denied = $this->authorizeView($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }

        $queryParams = $request->getQueryParams();
        $statusFilter = isset($queryParams['status']) && is_string($queryParams['status'])
            ? trim($queryParams['status'])
            : null;
        $rawFilterTier = $queryParams['filter_tier'] ?? null;
        $tierFilter = is_string($rawFilterTier) && trim($rawFilterTier) !== ''
            ? trim($rawFilterTier)
            : null;
        $rawActiveLevel = $queryParams['tier'] ?? ($queryParams['level'] ?? null);
        $currentLevel = is_string($rawActiveLevel) && trim($rawActiveLevel) !== ''
            ? SystemLevelResolver::resolveEffectiveLevel($rawActiveLevel)
            : SystemLevelResolver::resolveSessionLevel();

        $instances = $this->topologyService->listTiers($statusFilter, $tierFilter);
        $unpairedTiers = $this->topologyService->listUnpairedTiers();

        return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
            $this->twig,
            $this->psr17Factory
        ))->renderStandaloneWorkspace($request, 'server_instances', 'server/instances.twig', [
            'instances'      => $instances,
            'unpaired_tiers' => $unpairedTiers,
            'status_filter'  => $statusFilter,
            'current_level'  => $currentLevel,
            'page_title'     => 'Tiers and Instances',
            'last_refresh'   => date('Y-m-d H:i:s'),
        ], $ctx, 'tree', self::HTML_CONTENT_TYPE);
    }

    private function authorizeView(ServerRequestInterface $request, ?PermissionContext $ctx): ?ResponseInterface
    {
        $attrCtx = $request->getAttribute('permission_context');
        $resolved = $ctx
            ?? ($attrCtx instanceof PermissionContext ? $attrCtx : $this->contextFactory?->createFromRequest($request));
        if (!$resolved instanceof PermissionContext || !$resolved->isAuthenticated()) {
            return $this->plainResponse(401, 'Authentication required.');
        }

        if ($this->permissionGuard === null || $resolved->actorTierId !== AppTier::controlPlane()->tierId()) {
            return $this->plainResponse(403, 'Access denied to server instances topology.');
        }

        $allowed = $this->permissionGuard->canView($resolved, 'server_instances')
            || $this->permissionGuard->canTool($resolved, 'server_instances')
            || $this->permissionGuard->canTool($resolved, 'system_settings');

        return $allowed ? null : $this->plainResponse(403, 'Access denied to server instances topology.');
    }

    private function plainResponse(int $status, string $body): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::TEXT_CONTENT_TYPE);
        $response->getBody()->write($body);

        return $response;
    }
}
