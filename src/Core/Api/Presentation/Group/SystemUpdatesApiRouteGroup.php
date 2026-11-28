<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Admin\Updates\Presentation\Api\SystemUpdatesApiController;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes Panel Control-Plane manual ZIP update endpoints (`/api/v1/system/updates*`).
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class SystemUpdatesApiRouteGroup
{
    private const string PATH_OVERVIEW = '/api/v1/system/updates';
    private const string PATH_HISTORY = '/api/v1/system/updates/history';
    private const string PATH_INSPECT = '/api/v1/system/updates/inspect';
    private const string PATH_UPLOAD_CHUNK = '/api/v1/system/updates/upload-chunk';
    private const string PATH_APPLY = '/api/v1/system/updates/apply';
    private const string PATH_FINALIZE = '/api/v1/system/updates/finalize';

    public function __construct(
        private ResponseFactoryInterface $factory,
        private ?SystemUpdatesApiController $updatesApi = null,
    ) {
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        $isUpdatesPath = $path === self::PATH_OVERVIEW || str_starts_with($path, self::PATH_OVERVIEW . '/');
        if ($this->updatesApi === null || !$isUpdatesPath) {
            return null;
        }

        $method = strtoupper($req->getMethod());

        return $this->routeFixedEndpoint($path, $method, $req, $ctx)
            ?? $this->routeParameterizedEndpoint($path, $method, $req, $ctx);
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
                : $this->factory->createResponse(405),
            self::PATH_HISTORY => $method === 'GET'
                ? $this->updatesApi?->history($req, $ctx)
                : $this->factory->createResponse(405),
            self::PATH_INSPECT => $method === 'POST'
                ? $this->updatesApi?->inspect($req, $ctx)
                : $this->factory->createResponse(405),
            self::PATH_UPLOAD_CHUNK => $method === 'POST'
                ? $this->updatesApi?->uploadChunk($req, $ctx)
                : $this->factory->createResponse(405),
            self::PATH_APPLY => $method === 'POST'
                ? $this->updatesApi?->apply($req, $ctx)
                : $this->factory->createResponse(405),
            self::PATH_FINALIZE => $method === 'POST'
                ? $this->updatesApi?->finalize($req, $ctx)
                : $this->factory->createResponse(405),
            default => null,
        };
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
                : $this->factory->createResponse(405);
        }
        if (preg_match('#^/api/v1/system/updates/staged/([a-fA-F0-9]{32})$#', $path, $m) === 1) {
            return $method === 'DELETE'
                ? $this->updatesApi?->discardStaged($m[1], $req, $ctx)
                : $this->factory->createResponse(405);
        }

        return null;
    }
}
