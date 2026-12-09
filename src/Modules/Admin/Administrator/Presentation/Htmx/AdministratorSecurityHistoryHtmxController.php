<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Administrator\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Admin\Administrator\Application\Service\AdministratorSecurityHistoryServiceInterface;
use App\Modules\Admin\Administrator\Domain\Repository\AdministratorRepositoryInterface;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX Partial Controller for Administrator Security History Tabs.
 *
 * @package App\Modules\Admin\Administrator\Presentation\Htmx
 */
final readonly class AdministratorSecurityHistoryHtmxController
{
    private const int DEFAULT_LIMIT = 20;
    private const string ERROR_ADMIN_NOT_FOUND = 'Administrator record not found.';
    private const string ERROR_FORBIDDEN = 'Access denied to administrator security history.';

    public function __construct(
        private TwigEnvironment $twig,
        private Psr17Factory $responseFactory,
        private AdministratorSecurityHistoryServiceInterface $historyService,
        private ?PermissionGuard $permissionGuard = null,
        private ?AdministratorRepositoryInterface $adminRepository = null,
    ) {
    }

    /** GET /htmx/administrators/{id:\d+}/auth-history */
    public function authHistoryPartial(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $denied = $this->authorizeAccess($request, $id);
        if ($denied !== null) {
            return $denied;
        }

        try {
            $params = $request->getQueryParams();
            $limit = max(1, min((int) ($params['limit'] ?? self::DEFAULT_LIMIT), 100));
            $offset = max(0, (int) ($params['offset'] ?? 0));
            $status = isset($params['status']) && $params['status'] !== ''
                ? (int) $params['status']
                : null;

            $result = $this->historyService->getAuthHistory($id, $limit, $offset, $status);

            $html = $this->twig->render('@Administrator/partials/auth_history_stream.twig', [
                'record_id'      => $id,
                'items'          => $result['items'],
                'total'          => $result['total'],
                'limit'          => $limit,
                'offset'         => $offset,
                'status_filter'  => $status,
                'admin_username' => $result['admin_username'],
            ]);

            return $this->htmlResponse($html);
        } catch (RecordNotFoundException) {
            return $this->errorResponse(self::ERROR_ADMIN_NOT_FOUND);
        }
    }

    /** GET /htmx/administrators/{id:\d+}/password-changes */
    public function passwordChangesPartial(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $denied = $this->authorizeAccess($request, $id);
        if ($denied !== null) {
            return $denied;
        }

        try {
            $params = $request->getQueryParams();
            $limit = max(1, min((int) ($params['limit'] ?? self::DEFAULT_LIMIT), 100));
            $offset = max(0, (int) ($params['offset'] ?? 0));

            $result = $this->historyService->getPasswordChanges($id, $limit, $offset);

            $html = $this->twig->render('@Administrator/partials/password_change_stream.twig', [
                'record_id'      => $id,
                'items'          => $result['items'],
                'total'          => $result['total'],
                'limit'          => $limit,
                'offset'         => $offset,
                'admin_username' => $result['admin_username'],
            ]);

            return $this->htmlResponse($html);
        } catch (RecordNotFoundException) {
            return $this->errorResponse(self::ERROR_ADMIN_NOT_FOUND);
        }
    }

    /** GET /htmx/administrators/{id:\d+}/password-resets */
    public function passwordResetsPartial(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $denied = $this->authorizeAccess($request, $id);
        if ($denied !== null) {
            return $denied;
        }

        try {
            $params = $request->getQueryParams();
            $limit = max(1, min((int) ($params['limit'] ?? self::DEFAULT_LIMIT), 100));
            $offset = max(0, (int) ($params['offset'] ?? 0));

            $result = $this->historyService->getPasswordResets($id, $limit, $offset);

            $html = $this->twig->render('@Administrator/partials/password_reset_stream.twig', [
                'record_id'      => $id,
                'items'          => $result['items'],
                'total'          => $result['total'],
                'limit'          => $limit,
                'offset'         => $offset,
                'admin_username' => $result['admin_username'],
            ]);

            return $this->htmlResponse($html);
        } catch (RecordNotFoundException) {
            return $this->errorResponse(self::ERROR_ADMIN_NOT_FOUND);
        }
    }

    /** GET /htmx/administrators/{id:\d+}/login-map */
    public function loginMapPartial(int $id, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $denied = $this->authorizeAccess($request, $id);
        if ($denied !== null) {
            return $denied;
        }

        try {
            $result = $this->historyService->getLoginLocations($id);

            $installerConfig = InstallerConfigLoader::load();
            $mapUrl = (string) ($installerConfig['maps']['api_url'] ?? $_ENV['AMMONLY_MAP_API_URL'] ?? '');
            $mapKey = (string) ($installerConfig['maps']['api_key'] ?? $_ENV['AMMONLY_MAP_API_KEY'] ?? '');

            if ($mapUrl !== '') {
                $cleanUrl = rtrim($mapUrl, '/');
                $tileUrl = $mapKey !== ''
                    ? sprintf('%s/tile/{z}/{x}/{y}.png?key=%s', $cleanUrl, urlencode($mapKey))
                    : sprintf('%s/tile/{z}/{x}/{y}.png', $cleanUrl);
                $tileDarkUrl = $mapKey !== ''
                    ? sprintf('%s/tile-dark/{z}/{x}/{y}.png?key=%s', $cleanUrl, urlencode($mapKey))
                    : sprintf('%s/tile-dark/{z}/{x}/{y}.png', $cleanUrl);
            } else {
                $tileUrl = '';
                $tileDarkUrl = '';
            }

            $html = $this->twig->render('@Administrator/partials/login_map_stream.twig', [
                'record_id'          => $id,
                'locations'          => $result['items'],
                'total'              => $result['total'],
                'admin_username'     => $result['admin_username'],
                'tile_url'           => $tileUrl,
                'tile_dark_url'      => $tileDarkUrl,
            ]);

            return $this->htmlResponse($html);
        } catch (RecordNotFoundException) {
            return $this->errorResponse(self::ERROR_ADMIN_NOT_FOUND);
        }
    }

    private function authorizeAccess(?ServerRequestInterface $request, int $targetAdminId): ?ResponseInterface
    {
        $rawCtx = $request?->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request?->getAttribute('permission_context');
        if (!$rawCtx instanceof PermissionContext || !$rawCtx->isAuthenticated()) {
            return $this->errorResponse(self::ERROR_FORBIDDEN, 401);
        }

        if (
            $this->permissionGuard === null
            || $this->adminRepository === null
            || $rawCtx->actorTierId !== AppTier::panel()->tierId()
            || !$this->hasHistoryCapability($rawCtx)
        ) {
            return $this->errorResponse(self::ERROR_FORBIDDEN, 403);
        }

        $record = $this->resolveTargetRecord($targetAdminId);
        if ($record === null) {
            $denied = $this->errorResponse(self::ERROR_ADMIN_NOT_FOUND, 404);
        } else {
            $denied = $this->permissionGuard->canRecord($rawCtx, $record, 'view')
                ? null
                : $this->errorResponse(self::ERROR_FORBIDDEN, 403);
        }

        return $denied;
    }

    private function hasHistoryCapability(PermissionContext $ctx): bool
    {
        return $this->permissionGuard !== null && $this->permissionGuard->canView($ctx, 'system_users');
    }

    /** @return array<string, mixed>|null */
    private function resolveTargetRecord(int $targetAdminId): ?array
    {
        $admin = $this->adminRepository?->findById($targetAdminId);
        if ($admin === null) {
            return null;
        }

        return [
            'id'             => $admin->getId(),
            'module_name'    => 'system_users',
            'owner'          => $admin->getOwner(),
            'created_by'     => $admin->getCreatedBy(),
            'special_access' => $admin->getSpecialAccess(),
        ];
    }

    private function htmlResponse(string $html): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    private function errorResponse(string $message, int $status = 404): ResponseInterface
    {
        $safeMsg = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<div class="alert alert-danger m-3 d-flex align-items-center gap-2" role="alert">' .
            '<i class="bi bi-exclamation-octagon fs-4" aria-hidden="true"></i>' .
            '<div>' . $safeMsg . '</div></div>';

        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }
}
