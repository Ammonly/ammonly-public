<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Inventory\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\InventoryApplicationService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Web controller for managing dynamic inventory fields in module settings.
 */
final readonly class InventorySettingsWebController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';

    public function __construct(
        private InventoryApplicationService $inventoryService,
        private MetadataRepositoryInterface $metadataRepository,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?InstanceContextManagerInterface $instanceManager = null,
        private string $appProfile = 'admin',
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Renders inventory fields management page for a given module (GET /settings/modules/{id:\d+}/inventory-fields).
     */
    public function index(ServerRequestInterface $request, int $moduleId): ResponseInterface
    {
        $attr = $request->getAttribute(PermissionContext::class);
        $ctx = $attr instanceof PermissionContext ? $attr : $this->contextFactory?->createFromRequest($request);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            $unauth = $this->psr17Factory->createResponse(401)
                ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
            $unauth->getBody()->write('Authentication required.');

            return $unauth;
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canTool($ctx, 'module_builder')) {
            $denied = $this->psr17Factory->createResponse(403)
                ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
            $denied->getBody()->write('Forbidden: module_builder tool capability required.');

            return $denied;
        }

        $module = $this->metadataRepository->findModuleById($moduleId);
        $fields = $this->inventoryService->getInventoryFields($moduleId);
        $activeInstance = $this->instanceManager?->getActiveInstance();

        $html = $this->twig->render('inventory/index.twig', [
            'module'          => $module,
            'fields'          => $fields,
            'page_title'      => 'Dynamic Inventory Fields - ' . $module->label,
            'active_instance' => $activeInstance,
            'app_profile'     => $this->appProfile,
        ]);

        $response = $this->psr17Factory->createResponse(200)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
