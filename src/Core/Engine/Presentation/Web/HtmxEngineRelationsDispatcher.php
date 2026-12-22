<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles HTMX routing and rendering for module relations, GRID widget relations, and M:M relations.
 *
 * @package App\Core\Engine\Presentation\Web
 */
final readonly class HtmxEngineRelationsDispatcher
{
    private const string TEMPLATE_GRID_RELATIONS_TABLE = 'engine/partials/module_grid_relations_table.twig';
    private const string MIME_HTML_UTF8 = 'text/html; charset=UTF-8';
    private const string MIME_JSON_UTF8 = 'application/json; charset=UTF-8';

    /**
     * HtmxEngineRelationsDispatcher constructor.
     */
    public function __construct(
        private HtmxEngineRequestHandler $parent,
        private ?PermissionGuard $guard = null,
    ) {
    }

    /**
     * Routes relation-related actions.
     */
    public function route(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        if (strtoupper($r->getMethod()) === 'GET' && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return $this->routeGridRelations($r, $ctx)
            ?? $this->routeModuleRelations($r, $ctx)
            ?? $this->routeRelation1m($r, $ctx)
            ?? $this->routeRelationMm($r, $ctx);
    }

    private function routeRelation1m(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        if (preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/(\d+)/relations-1m/([a-zA-Z0-9_-]+)$#', $path, $m) !== 1) {
            return null;
        }
        if ($r->getMethod() !== 'GET') {
            return $this->parent->getFactory()->createResponse(405);
        }

        return (new Support\Relation1mHtmxTableRenderer(
            $this->parent->getEngineApi()->getCrudService(),
            $this->parent->getFactory()
        ))->render(
            $r,
            HtmxEngineDispatchHandler::normalizeModuleSlug($m[1]),
            (int) $m[2],
            HtmxEngineDispatchHandler::normalizeModuleSlug($m[3]),
            $ctx
        );
    }

    /**
     * Routes GRID widget relations listing and deletion for modules and widgets.
     */
    private function routeGridRelations(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        $isList = $path === '/htmx/engine/system_relations_grid/list';
        $isDelete = preg_match('#^/htmx/engine/system_relations_grid/(\d+)$#', $path, $m) === 1
            && $r->getMethod() === 'DELETE';
        if (!$isList && !$isDelete) {
            return null;
        }
        if (!$this->canManageSystemModules($ctx, $isDelete ? 'DELETE' : $r->getMethod())) {
            return $this->parent->getFactory()->createResponse($ctx->isAuthenticated() ? 403 : 401);
        }

        return $isList
            ? $this->handleGridRelationsList($r, $ctx)
            : $this->handleGridRelationDelete((int) $m[1], $r, $ctx);
    }

    private function canManageSystemModules(PermissionContext $ctx, string $method = 'GET'): bool
    {
        $guard = $this->resolveGuard();
        if ($guard === null || !$ctx->isAuthenticated()) {
            return false;
        }
        if (strtoupper($method) === 'GET') {
            return $guard->canView($ctx, 'system_modules')
                || $guard->canAction($ctx, 'edit', 'system_modules');
        }

        return $guard->canAction($ctx, 'edit', 'system_modules')
            || $guard->canAction($ctx, 'manage_fields', 'system_modules')
            || $guard->canAction($ctx, 'manage_relations', 'system_modules');
    }

    private function resolveGuard(): ?PermissionGuard
    {
        if ($this->guard !== null) {
            return $this->guard;
        }

        try {
            return $this->parent->getEngineApi()->getCrudService()->getPermissionGuard();
        } catch (\Exception $e) {
            error_log('[HtmxEngineRelationsDispatcher] PermissionGuard unavailable: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Handles listing of GRID widget placement relations.
     */
    private function handleGridRelationsList(ServerRequestInterface $r, PermissionContext $ctx): ResponseInterface
    {
        $queryParams = $r->getQueryParams();
        $moduleId = isset($queryParams['module_id']) && is_numeric($queryParams['module_id'])
            ? (int) $queryParams['module_id']
            : null;
        $widgetId = isset($queryParams['widget_id']) && is_numeric($queryParams['widget_id'])
            ? (int) $queryParams['widget_id']
            : null;
        $rawReturn = (string) ($queryParams['return_url'] ?? '');
        $returnUrl = $rawReturn !== '' ? SafeRedirectPathNormalizer::normalize($rawReturn, '') : '';

        try {
            $records = $this->parent->getModuleRelationsApi()->listGridRelations($moduleId, $widgetId, $ctx);
        } catch (PermissionDeniedException $e) {
            $code = (int) $e->getCode() === 401 ? 401 : 403;

            return $this->parent->getFactory()->createResponse($code);
        }

        $acceptHeader = $r->getHeaderLine('Accept');
        $isHtmx = $r->hasHeader('HX-Request');

        if (!$isHtmx && str_contains($acceptHeader, 'application/json') && !str_contains($acceptHeader, 'text/html')) {
            return $this->createJsonResponse([
                'success' => true,
                'status'  => true,
                'data'    => ['records' => $records, 'total' => count($records)],
            ], 200);
        }

        return $this->renderGridRelationsTable($records, $moduleId, $widgetId, $returnUrl);
    }

    /**
     * Handles deletion of a GRID widget placement relation.
     */
    private function handleGridRelationDelete(
        int $relationId,
        ServerRequestInterface $r,
        PermissionContext $ctx,
    ): ResponseInterface {
        try {
            $deleted = $this->parent->getModuleRelationsApi()->deleteGridRelation($relationId, $ctx);
        } catch (PermissionDeniedException $e) {
            $code = (int) $e->getCode() === 401 ? 401 : 403;

            return $this->parent->getFactory()->createResponse($code);
        }

        if ($r->hasHeader('HX-Request')) {
            return $this->createHtmlResponse('', $deleted ? 200 : 404);
        }

        $statusCode = $deleted ? 200 : 404;
        $payload = $deleted
            ? ['success' => true, 'data' => ['deleted_id' => $relationId]]
            : ['success' => false, 'error' => 'Relation not found'];

        return $this->createJsonResponse($payload, $statusCode);
    }

    /**
     * Routes module fields reordering and relation management endpoints.
     */
    private function routeModuleRelations(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        if (!str_starts_with($path, '/htmx/engine/system_modules/')) {
            return null;
        }

        if (!$this->canManageSystemModules($ctx, $r->getMethod())) {
            return $this->parent->getFactory()->createResponse($ctx->isAuthenticated() ? 403 : 401);
        }

        $fieldsApi = $this->parent->getModuleFieldsApi();
        $relationsApi = $this->parent->getModuleRelationsApi();
        $factory = $this->parent->getFactory();

        return match (true) {
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/fields/reorder$#', $path, $m)
                => match ($r->getMethod()) {
                    'POST', 'PUT', 'PATCH' => $fieldsApi->reorder($r, (int) $m[1], $ctx),
                    default                => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/fields/(\d+)/toggle-global-search$#', $path, $m)
                => match ($r->getMethod()) {
                    'POST'  => $fieldsApi->toggleGlobalSearch((int) $m[1], (int) $m[2], $r, $ctx),
                    default => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/fields/(\d+)/toggle-quick-create$#', $path, $m)
                => match ($r->getMethod()) {
                    'POST'  => $fieldsApi->toggleQuickCreate((int) $m[1], (int) $m[2], $r, $ctx),
                    default => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/fields/(\d+)/display-mode$#', $path, $m)
                => match ($r->getMethod()) {
                    'POST'  => $fieldsApi->updateDisplayMode($r, (int) $m[1], (int) $m[2], $ctx),
                    default => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/fields/(\d+)$#', $path, $m)
                => match ($r->getMethod()) {
                    'DELETE' => $fieldsApi->delete((int) $m[1], (int) $m[2], $r, $ctx),
                    default  => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/fields$#', $path, $m)
                => match ($r->getMethod()) {
                    'GET'    => $fieldsApi->list((int) $m[1], $r, $ctx),
                    'POST'   => $fieldsApi->create($r, (int) $m[1], $ctx),
                    default  => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/filters/(\d+)$#', $path, $m)
                => match ($r->getMethod()) {
                    'DELETE' => $relationsApi->deleteFilter((int) $m[1], (int) $m[2], $r, $ctx),
                    default  => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/filters$#', $path, $m)
                => match ($r->getMethod()) {
                    'GET'   => $relationsApi->listFilters((int) $m[1], $r, $ctx),
                    default => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/relations/filters$#', $path, $m)
                => match ($r->getMethod()) {
                    'GET'   => $relationsApi->availableFilters((int) $m[1], $r, $ctx),
                    default => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/picklists/(\d+)$#', $path, $m)
                => match ($r->getMethod()) {
                    'DELETE' => $relationsApi->deletePicklist((int) $m[1], (int) $m[2], $r, $ctx),
                    default  => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/picklists$#', $path, $m)
                => match ($r->getMethod()) {
                    'GET'   => $relationsApi->listPicklists((int) $m[1], $r, $ctx),
                    default => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_modules/(\d+)/relations/picklists$#', $path, $m)
                => match ($r->getMethod()) {
                    'GET'   => $relationsApi->availablePicklists((int) $m[1], $r, $ctx),
                    default => $factory->createResponse(405),
                },
            default => null,
        };
    }

    /**
     * Routes many-to-many relationship actions.
     */
    private function routeRelationMm(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $relationMmApi = $this->parent->getRelationMmApi();
        if ($relationMmApi === null) {
            return null;
        }

        $path = $this->parent->getPath();
        $factory = $this->parent->getFactory();

        return match (true) {
            (bool) preg_match(
                '#^/htmx/engine/([a-zA-Z0-9_-]+)/(\d+)/relations/([a-zA-Z0-9_-]+)/picker$#',
                $path,
                $m
            ) => match ($r->getMethod()) {
                'GET' => $relationMmApi->picker(
                    $r,
                    HtmxEngineDispatchHandler::normalizeModuleSlug($m[1]),
                    (int) $m[2],
                    HtmxEngineDispatchHandler::normalizeModuleSlug($m[3]),
                    $ctx
                ),
                default => $factory->createResponse(405),
            },
            (bool) preg_match(
                '#^/htmx/engine/([a-zA-Z0-9_-]+)/(\d+)/relations/([a-zA-Z0-9_-]+)/link$#',
                $path,
                $m
            ) => match ($r->getMethod()) {
                'POST' => $relationMmApi->link(
                    $r,
                    HtmxEngineDispatchHandler::normalizeModuleSlug($m[1]),
                    (int) $m[2],
                    HtmxEngineDispatchHandler::normalizeModuleSlug($m[3]),
                    $ctx
                ),
                default => $factory->createResponse(405),
            },
            (bool) preg_match(
                '#^/htmx/engine/([a-zA-Z0-9_-]+)/(\d+)/relations/([a-zA-Z0-9_-]+)/unlink/(\d+)$#',
                $path,
                $m
            ) => match ($r->getMethod()) {
                'DELETE', 'POST' => $relationMmApi->unlink(
                    HtmxEngineDispatchHandler::normalizeModuleSlug($m[1]),
                    (int) $m[2],
                    HtmxEngineDispatchHandler::normalizeModuleSlug($m[3]),
                    (int) $m[4],
                    $ctx
                ),
                default => $factory->createResponse(405),
            },
            (bool) preg_match(
                '#^/htmx/engine/([a-zA-Z0-9_-]+)/(\d+)/relations/([a-zA-Z0-9_-]+)$#',
                $path,
                $m
            ) => match ($r->getMethod()) {
                'GET' => $relationMmApi->list(
                    HtmxEngineDispatchHandler::normalizeModuleSlug($m[1]),
                    (int) $m[2],
                    HtmxEngineDispatchHandler::normalizeModuleSlug($m[3]),
                    $ctx
                ),
                default => $factory->createResponse(405),
            },
            default => null,
        };
    }

    /** @param array<int, array<string, mixed>> $records */
    private function renderGridRelationsTable(
        array $records,
        ?int $moduleId,
        ?int $widgetId,
        string $returnUrl,
    ): ResponseInterface {
        $twig = $this->parent->getTwig();
        if ($twig === null) {
            return $this->createHtmlResponse('');
        }

        $html = $twig->render(self::TEMPLATE_GRID_RELATIONS_TABLE, [
            'records'        => $records,
            'module_id'      => $moduleId,
            'widget_id'      => $widgetId,
            'return_url'     => $returnUrl,
            'is_widget_view' => $widgetId !== null && $widgetId > 0,
        ]);

        return $this->createHtmlResponse($html);
    }

    /** @param array<string, mixed> $payload */
    private function createJsonResponse(array $payload, int $status): ResponseInterface
    {
        $res = $this->parent->getFactory()->createResponse($status)
            ->withHeader('Content-Type', self::MIME_JSON_UTF8);
        $res->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE));

        return $res;
    }

    private function createHtmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $res = $this->parent->getFactory()->createResponse($status)
            ->withHeader('Content-Type', self::MIME_HTML_UTF8);
        $res->getBody()->write($html);

        return $res;
    }
}
