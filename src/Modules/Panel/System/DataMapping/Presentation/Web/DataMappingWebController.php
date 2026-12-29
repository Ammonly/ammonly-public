<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\DataMapping\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\DataMappingApplicationService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Web controller for Data Mapping configuration and management interface.
 */
final readonly class DataMappingWebController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';
    private const string MODULE_NAME = 'data_mapping';

    private ?PermissionGuard $permissionGuard;

    public function __construct(
        private DataMappingApplicationService $mappingService,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?InstanceContextManagerInterface $instanceManager = null,
        private string $appProfile = 'admin',
        ?PermissionGuard $permissionGuard = null,
        private ?SessionInterface $session = null,
    ) {
        $this->permissionGuard = $permissionGuard;
    }

    /**
     * Renders data mapping settings index view.
     */
    public function index(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $modules = $this->mappingService->findAllActiveModules();
        $mappings = $this->mappingService->getAllMappings();

        $modulesMap = [];
        foreach ($modules as $module) {
            $modulesMap[$module->id] = $module;
        }

        $enrichedMappings = [];
        foreach ($mappings as $mapping) {
            $sourceId = (int) ($mapping['source_module_id'] ?? 0);
            $targetId = (int) ($mapping['target_module_id'] ?? 0);
            $enrichedMappings[] = [
                'id' => $mapping['id'] ?? 0,
                'source_module_id' => $sourceId,
                'target_module_id' => $targetId,
                'source_module' => $modulesMap[$sourceId] ?? null,
                'target_module' => $modulesMap[$targetId] ?? null,
                'mapping_name' => $mapping['mapping_name'] ?? 'Mapping',
                'is_active' => $mapping['is_active'] ?? 1,
            ];
        }

        $viewData = [
            'app_profile' => $this->appProfile,
            'active_instance' => $this->instanceManager?->getActiveInstance(),
            'modules' => $modules,
            'mappings' => $enrichedMappings,
        ];
        if ($request !== null) {
            return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
                $this->twig,
                $this->psr17Factory
            ))->renderStandaloneWorkspace($request, self::MODULE_NAME, 'data_mapping/index.twig', $viewData);
        }

        return $this->htmlResponse($this->twig->render('data_mapping/index.twig', $viewData));
    }

    private function authorize(?ServerRequestInterface $request): ?ResponseInterface
    {
        $ctx = $this->resolvePermissionContext($request);
        if (
            $ctx === null
            || !$ctx->isAuthenticated()
            || $this->permissionGuard === null
            || !$this->permissionGuard->canView($ctx, self::MODULE_NAME)
        ) {
            return $this->htmlResponse('Forbidden', 403);
        }

        return null;
    }

    private function resolvePermissionContext(?ServerRequestInterface $request): ?PermissionContext
    {
        $attrCtx = $request?->getAttribute('permission_context');
        if ($attrCtx instanceof PermissionContext) {
            return $attrCtx;
        }
        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        if ($request !== null) {
            return (new PermissionContextFactory($session))->createFromRequest($request);
        }
        $user = $session?->get('user');

        return is_array($user) && !empty($user['id']) ? PermissionContext::fromSession($user, '127.0.0.1') : null;
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
