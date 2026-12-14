<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Contract\ModuleWorkspaceProviderInterface;
use App\Core\Engine\Application\Workspace\MetadataDrivenModuleWorkspaceProvider;
use App\Core\Engine\Application\Workspace\ModuleWorkspaceRegistry;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Central renderer for primary module workspaces (`module_workspace` / `#1080 view_type = 'tree'|'dashboard'`).
 *
 * Bridges both metadata-driven Engine modules (`ModuleWorkspaceRegistry`) and dedicated domain workspace
 * controllers onto the unified `EngineWebResponseOrchestrator` (`MenuRouteContext`, `#1080` layout/style,
 * and `X-Ammonly-Surface` View Transitions).
 */
final readonly class CentralModuleWorkspaceRenderer
{
    private EngineWebResponseOrchestrator $orchestrator;
    private ModuleWorkspaceRegistry $registry;

    public function __construct(
        TwigEnvironment $twig,
        ResponseFactoryInterface $responseFactory,
        ?EngineWebResponseOrchestrator $orchestrator = null,
        ?ModuleWorkspaceRegistry $registry = null,
        ?ViewTemplateResolverService $viewTemplateResolver = null,
    ) {
        $this->orchestrator = $orchestrator
            ?? new EngineWebResponseOrchestrator($twig, $responseFactory, $viewTemplateResolver);
        $this->registry = $registry
            ?? new ModuleWorkspaceRegistry([new MetadataDrivenModuleWorkspaceProvider()]);
    }

    public function getOrchestrator(): EngineWebResponseOrchestrator
    {
        return $this->orchestrator;
    }

    public function getRegistry(): ModuleWorkspaceRegistry
    {
        return $this->registry;
    }

    /**
     * Renders a module's primary workspace if a `ModuleWorkspaceProviderInterface` handles `$module`.
     *
     * @param array<string, mixed> $baseContext
     */
    public function tryRenderModuleWorkspace(
        ServerRequestInterface $request,
        ModuleMetadata $module,
        PermissionContext $permissionContext,
        array $baseContext = [],
    ): ?ResponseInterface {
        $provider = $this->registry->resolveForModule($module);
        if ($provider === null) {
            return null;
        }

        return $this->renderProviderWorkspace($request, $module, $permissionContext, $provider, $baseContext);
    }

    /**
     * @param array<string, mixed> $baseContext
     */
    public function renderProviderWorkspace(
        ServerRequestInterface $request,
        ModuleMetadata $module,
        PermissionContext $permissionContext,
        ModuleWorkspaceProviderInterface $provider,
        array $baseContext = [],
    ): ResponseInterface {
        $menuRoute = $this->orchestrator->extractMenuRoute($request);
        $interiorTemplate = $provider->resolveWorkspaceTemplate($module, $request);
        $providerData = $provider->buildWorkspaceContext($module, $permissionContext, $menuRoute, $request);
        $viewData = array_merge($baseContext, $providerData, [
            'request'           => $request,
            'module'            => $module,
            'current_module'    => $module->name,
            'current_user_id'   => $permissionContext->actorUserId,
            'view_type'         => 'tree',
            'workspace_partial' => $providerData['workspace_partial'] ?? $interiorTemplate,
        ]);

        return $this->orchestrator->renderSurface(
            $request,
            'engine/workspace_board.twig',
            $viewData,
            'tree',
            $permissionContext
        );
    }

    /**
     * Renders a dedicated module workspace template with full `MenuRouteContext`, `#1080` ViewTemplate,
     * and `X-Ammonly-Surface` partial swap support.
     *
     * @param array<string, mixed> $viewData
     */
    public function renderStandaloneWorkspace(
        ServerRequestInterface $request,
        string $moduleName,
        string $template,
        array $viewData,
        ?PermissionContext $context = null,
        string $viewType = 'tree',
        string $contentType = 'text/html; charset=utf-8',
    ): ResponseInterface {
        $enriched = array_merge([
            'request'        => $request,
            'current_module' => $moduleName,
            'view_type'      => $viewType,
        ], $viewData);

        return $this->orchestrator->renderSurface($request, $template, $enriched, $viewType, $context, $contentType);
    }
}
