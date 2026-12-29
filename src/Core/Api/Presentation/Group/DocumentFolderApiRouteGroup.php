<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Documents\Presentation\Api\DocumentFolderApiController;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes `/api/v1/documents/folders*` endpoints to `DocumentFolderApiController`.
 */
final readonly class DocumentFolderApiRouteGroup
{
    private ResponseFactoryInterface $factory;

    public function __construct(
        private ?DocumentFolderApiController $folderApi = null,
        ?ResponseFactoryInterface $factory = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        if ($this->folderApi === null || !str_starts_with($path, '/api/v1/documents/folders')) {
            return null;
        }

        $method = strtoupper($req->getMethod());
        $response = null;
        if ($path === '/api/v1/documents/folders') {
            $response = match ($method) {
                'GET'   => $this->folderApi->actionTree($ctx),
                'POST'  => $this->folderApi->actionCreate($req, $ctx),
                default => $this->methodNotAllowed('GET, POST', $req),
            };
        } elseif ($path === '/api/v1/documents/folders/assign') {
            $response = $method === 'POST'
                ? $this->folderApi->actionAssign($req, $ctx)
                : $this->methodNotAllowed('POST', $req);
        } elseif (preg_match('#^/api/v1/documents/folders/(\d+)$#', $path, $m) === 1) {
            $folderId = (int) $m[1];
            $response = match ($method) {
                'PUT', 'PATCH' => $this->folderApi->actionUpdate($req, $folderId, $ctx),
                'DELETE'       => $this->folderApi->actionDelete($folderId, $ctx),
                default        => $this->methodNotAllowed('PUT, PATCH, DELETE', $req),
            };
        }

        return $response;
    }

    private function methodNotAllowed(string $allow, ServerRequestInterface $req): ResponseInterface
    {
        return (new ApiJsonResponder($this->factory))
            ->error('Method not allowed.', 405, null, 'METHOD_NOT_ALLOWED', $req)
            ->withHeader('Allow', $allow);
    }
}
