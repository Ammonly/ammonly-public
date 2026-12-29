<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\Server\Updates\Presentation\Api\SystemHotfixesApiController;
use App\Modules\Panel\Server\Updates\Presentation\Api\SystemOfflineModeApiController;
use App\Modules\Panel\Server\Updates\Presentation\Api\SystemUpdatesApiController;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes Panel Control-Plane release update and manual hotfix endpoints (`/api/v1/system/updates*`).
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class SystemUpdatesApiRouteGroup
{
    private const string PATH_OVERVIEW = '/api/v1/system/updates';
    private const string PATH_VERIFY_INTEGRITY = '/api/v1/system/updates/verify-integrity';
    private const string PATH_HISTORY = '/api/v1/system/updates/history';
    private const string PATH_INSPECT = '/api/v1/system/updates/inspect';
    private const string PATH_UPLOAD_CHUNK = '/api/v1/system/updates/upload-chunk';
    private const string PATH_INSPECT_URL = '/api/v1/system/updates/inspect-url';
    private const string PATH_APPLY = '/api/v1/system/updates/apply';
    private const string PATH_FINALIZE = '/api/v1/system/updates/finalize';
    private const string PATH_HOTFIXES = '/api/v1/system/updates/hotfixes';
    private const string PATH_HOTFIXES_INSPECT = '/api/v1/system/updates/hotfixes/inspect';
    private const string PATH_HOTFIXES_INSPECT_URL = '/api/v1/system/updates/hotfixes/inspect-url';
    private const string PATH_HOTFIXES_APPLY = '/api/v1/system/updates/hotfixes/apply';
    private const string PATH_OFFLINE = '/api/v1/system/updates/offline';
    private const string PATH_OFFLINE_PREVIEW_TOKEN = '/api/v1/system/updates/offline/preview-token';

    private ?SystemHotfixesApiController $hotfixesApi;

    public function __construct(
        private ResponseFactoryInterface $factory,
        private ?SystemUpdatesApiController $updatesApi = null,
        ?SystemHotfixesApiController $hotfixesApi = null,
        private ?SystemOfflineModeApiController $offlineApi = null,
    ) {
        $this->hotfixesApi = $hotfixesApi ?? $updatesApi?->createHotfixesController();
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        $isUpdatesPath = $path === self::PATH_OVERVIEW || str_starts_with($path, self::PATH_OVERVIEW . '/');
        if (!$isUpdatesPath || ($this->updatesApi === null && $this->offlineApi === null)) {
            return null;
        }

        $method = strtoupper($req->getMethod());
        $offlineRes = $this->routeOfflineEndpoint($path, $method, $req, $ctx);
        if ($offlineRes !== null || $this->updatesApi === null) {
            return $offlineRes;
        }

        return $this->routeFixedEndpoint($path, $method, $req, $ctx)
            ?? $this->routeHotfixEndpoint($path, $method, $req, $ctx)
            ?? $this->routeParameterizedEndpoint($path, $method, $req, $ctx);
    }

    private function routeOfflineEndpoint(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->offlineApi === null) {
            return null;
        }

        return match ($path) {
            self::PATH_OFFLINE => match ($method) {
                'GET'   => $this->offlineApi->status($req, $ctx),
                'PUT'   => $this->offlineApi->toggle($req, $ctx),
                default => $this->methodNotAllowed('GET, PUT', $req),
            },
            self::PATH_OFFLINE_PREVIEW_TOKEN => $method === 'POST'
                ? $this->offlineApi->issuePreviewToken($req, $ctx)
                : $this->methodNotAllowed('POST', $req),
            default => null,
        };
    }

    private function routeFixedEndpoint(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        return match ($path) {
            self::PATH_OVERVIEW => $method === 'GET'
                ? $this->updatesApi?->overview($req, $ctx)
                : $this->methodNotAllowed('GET', $req),
            self::PATH_VERIFY_INTEGRITY => $method === 'POST'
                ? $this->updatesApi?->verifyIntegrity($req, $ctx)
                : $this->methodNotAllowed('POST', $req),
            self::PATH_HISTORY => $method === 'GET'
                ? $this->updatesApi?->history($req, $ctx)
                : $this->methodNotAllowed('GET', $req),
            self::PATH_INSPECT => $method === 'POST'
                ? $this->updatesApi?->inspect($req, $ctx)
                : $this->methodNotAllowed('POST', $req),
            self::PATH_UPLOAD_CHUNK => $method === 'POST'
                ? $this->updatesApi?->uploadChunk($req, $ctx)
                : $this->methodNotAllowed('POST', $req),
            self::PATH_INSPECT_URL => $method === 'POST'
                ? $this->updatesApi?->inspectUrl($req, $ctx)
                : $this->methodNotAllowed('POST', $req),
            self::PATH_APPLY => $method === 'POST'
                ? $this->updatesApi?->apply($req, $ctx)
                : $this->methodNotAllowed('POST', $req),
            self::PATH_FINALIZE => $method === 'POST'
                ? $this->updatesApi?->finalize($req, $ctx)
                : $this->methodNotAllowed('POST', $req),
            default => null,
        };
    }

    private function routeHotfixEndpoint(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->hotfixesApi === null) {
            return null;
        }

        $fixed = match ($path) {
            self::PATH_HOTFIXES => $method === 'GET'
                ? $this->hotfixesApi->list($req, $ctx)
                : $this->methodNotAllowed('GET', $req),
            self::PATH_HOTFIXES_INSPECT => $method === 'POST'
                ? $this->hotfixesApi->inspectZip($req, $ctx)
                : $this->methodNotAllowed('POST', $req),
            self::PATH_HOTFIXES_INSPECT_URL => $method === 'POST'
                ? $this->hotfixesApi->inspectUrl($req, $ctx)
                : $this->methodNotAllowed('POST', $req),
            self::PATH_HOTFIXES_APPLY => $method === 'POST'
                ? $this->hotfixesApi->apply($req, $ctx)
                : $this->methodNotAllowed('POST', $req),
            default => null,
        };
        if ($fixed !== null) {
            return $fixed;
        }

        return $this->routeParameterizedHotfixEndpoint($path, $method, $req, $ctx);
    }

    private function routeParameterizedHotfixEndpoint(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/system/updates/hotfixes/(\d+)$#', $path, $m) === 1) {
            return $method === 'GET'
                ? $this->hotfixesApi?->detail((int) $m[1], $req, $ctx)
                : $this->methodNotAllowed('GET', $req);
        }

        return null;
    }

    private function routeParameterizedEndpoint(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/system/updates/history/(\d+)$#', $path, $m) === 1) {
            return $method === 'GET'
                ? $this->updatesApi?->historyDetail((int) $m[1], $req, $ctx)
                : $this->methodNotAllowed('GET', $req);
        }
        if (preg_match('#^/api/v1/system/updates/staged/([a-fA-F\d]{32})$#', $path, $m) === 1) {
            return $method === 'DELETE'
                ? $this->updatesApi?->discardStaged($m[1], $req, $ctx)
                : $this->methodNotAllowed('DELETE', $req);
        }

        return null;
    }

    private function methodNotAllowed(string $allow, ServerRequestInterface $req): ResponseInterface
    {
        return (new ApiJsonResponder($this->factory))
            ->error('Method not allowed.', 405, null, 'METHOD_NOT_ALLOWED', $req)
            ->withHeader('Allow', $allow);
    }
}
