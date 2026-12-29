<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapApiClientInterface;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\SmartMapLoadBalancer;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Map Full-Page Web Controller with fail-close authentication and CBAC enforcement.
 *
 * @package App\Modules\Workspace\Desk\Maps\Presentation\Web
 */
final readonly class MapWebController
{
    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private MapApiClientInterface $mapClient,
        private ?SmartMapLoadBalancer $loadBalancer = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Handles GET /maps.
     */
    public function actionIndex(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->resolveContext($request);
        if ($context === null || !$context->isAuthenticated()) {
            return $this->textResponse(401, 'Authentication required.');
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canView($context, 'maps', 'maps')) {
            return $this->textResponse(403, 'Access denied.');
        }

        $params = $request->getQueryParams();
        $targetModule = isset($params['module']) ? (string) $params['module'] : '';
        $targetId = isset($params['id']) ? (int) $params['id'] : 0;
        $batchIds = isset($params['ids']) && is_string($params['ids'])
            ? array_slice(array_values(array_filter(array_map('intval', explode(',', $params['ids'])))), 0, 200)
            : [];

        $tileUrl = $this->mapClient->getTileUrlTemplate();
        $tileDarkUrl = $this->mapClient->getDarkTileUrlTemplate();
        $maptiler = $this->loadBalancer?->getProvider('maptiler');
        $tileMaptilerUrl = $maptiler?->getTileUrlTemplate(false) ?? '';
        $tileDarkMaptilerUrl = $maptiler?->getTileUrlTemplate(true) ?? '';

        $isLocalAvailable = trim($tileUrl) !== '';
        $isMaptilerAvailable = trim($tileMaptilerUrl) !== '';
        $isMapConfigured = $isLocalAvailable || $isMaptilerAvailable;

        $activeProviderLabel = 'Map server inactive';
        if ($isLocalAvailable) {
            $activeProviderLabel = 'Ammonly Maps Engine (Poland)';
        } elseif ($isMaptilerAvailable) {
            $activeProviderLabel = 'MapTiler Cloud (Global)';
        }

        $html = $this->twig->render('modules/map/index.twig', [
            'page_title'             => 'Ammonly Maps',
            'tile_url_template'      => $tileUrl,
            'tile_dark_url_template' => $tileDarkUrl,
            'tile_maptiler_url'      => $tileMaptilerUrl,
            'tile_dark_maptiler_url' => $tileDarkMaptilerUrl,
            'api_base_url'           => $this->mapClient->getApiUrl(),
            'current_user'           => $this->currentUser,
            'target_module'          => $targetModule,
            'target_id'              => $targetId,
            'batch_ids'              => $batchIds,
            'is_map_configured'      => $isMapConfigured,
            'active_provider_label'  => $activeProviderLabel,
            'current_module'         => 'maps',
            'view_type'              => 'list',
        ]);

        return $this->textResponse(200, $html);
    }

    private function resolveContext(ServerRequestInterface $request): ?PermissionContext
    {
        $attr = $request->getAttribute(PermissionContext::class) ?? $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }
        if ($this->contextFactory !== null) {
            return $this->contextFactory->createFromRequest($request);
        }

        return null;
    }

    private function textResponse(int $status, string $body): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($body);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
