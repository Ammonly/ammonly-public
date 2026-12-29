<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Application\DTO\Record360RelationModalQueryDto;
use App\Core\RecordView\Application\Service\Record360RelationListModalService;
use App\Core\RecordView\Application\Service\Record360ZoneService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Presentation HTMX controller rendering lazy Record 360° workspace zones
 * (`/htmx/record-360/{module}/{id}/{zone}`) and full Relation List Modals
 * (`/htmx/record-360/{module}/{id}/relations/{targetModule}/modal`).
 */
final readonly class Record360ZoneHtmxController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';

    public function __construct(
        private ?TwigEnvironment $twig,
        private Psr17Factory $psr17,
        private Record360ZoneService $zoneService,
        private ?Record360RelationListModalService $relationModalService = null,
    ) {
    }

    public function actionZone(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        string $zone,
        PermissionContext $context,
    ): ResponseInterface {
        if (!$context->isAuthenticated()) {
            return $this->unauthorizedResponse($request);
        }

        $result = $this->twig !== null
            ? $this->zoneService->loadZone($moduleName, $recordId, $zone, $context, $this->resolveLevel($request))
            : ['status' => 404];

        return $this->renderServiceResult($request, $result);
    }

    public function actionRelationModal(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        string $targetModule,
        PermissionContext $context,
    ): ResponseInterface {
        if (!$context->isAuthenticated()) {
            return $this->unauthorizedResponse($request);
        }
        $queryDto = Record360RelationModalQueryDto::fromQueryParams($request->getQueryParams());
        $result = ($this->twig !== null && $this->relationModalService !== null)
            ? $this->relationModalService->loadModal(
                $moduleName, $recordId, $targetModule, $queryDto, $context, $this->resolveLevel($request)
            )
            : ['status' => 404];

        return $this->renderServiceResult($request, $result);
    }

    /**
     * @param array{status: int, template?: string, variables?: array<string, mixed>} $result
     */
    private function renderServiceResult(ServerRequestInterface $request, array $result): ResponseInterface
    {
        $status = $result['status'];
        if ($this->twig === null || $status !== 200 || !isset($result['template'], $result['variables'])) {
            return $status === 401 ? $this->unauthorizedResponse($request) : $this->psr17->createResponse($status);
        }

        $vars = array_merge($result['variables'], [
            'current_base' => $this->resolveBasePath($request),
        ]);
        $html = $this->twig->render($result['template'], $vars);

        $response = $this->psr17->createResponse(200)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }

    private function unauthorizedResponse(ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->psr17->createResponse(401)
            ->withHeader('Content-Type', 'text/plain; charset=UTF-8');
        if ($request->hasHeader('HX-Request')) {
            $loginPath = rtrim($this->resolveBasePath($request), '/') . '/login';
            $response = $response->withHeader('HX-Redirect', $loginPath);
        }

        return $response;
    }

    private function resolveLevel(ServerRequestInterface $request): ?string
    {
        $query = $request->getQueryParams();
        $headerTier = trim($request->getHeaderLine('X-Admin-Tier'));
        $raw = $query['level'] ?? ($query['tier']
            ?? ($headerTier !== '' ? $headerTier : ($request->getAttribute('tier') ?? null)));

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('base_path');
        if (is_string($attr)) {
            return $attr;
        }
        $global = $this->twig?->getGlobals()['base_path'] ?? '';

        return is_string($global) ? $global : '';
    }
}
