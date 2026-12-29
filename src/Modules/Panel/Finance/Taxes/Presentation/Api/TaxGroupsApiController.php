<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Modules\Panel\Finance\Taxes\Application\DTO\TaxGroupDto;
use App\Modules\Panel\Finance\Taxes\Application\Service\TaxApplicationService;
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxGroup;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;

/**
 * REST API controller for managing tax groups.
 */
final readonly class TaxGroupsApiController
{
    use ApiResponseTrait;
    use TaxApiAuthorizationTrait;

    /**
     * TaxGroupsApiController constructor.
     */
    public function __construct(
        private TaxApplicationService $taxService,
        private Psr17Factory $psr17Factory,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * List all tax groups (GET /api/v1/tax/groups).
     */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard)) !== null) {
            return $denied;
        }

        $params = $request->getQueryParams();
        $filters = [];

        if (isset($params['is_active'])) {
            $filters['is_active'] = (int) $params['is_active'];
        }

        $groups = $this->taxService->getTaxGroups($filters);
        $data = array_map(static fn(TaxGroup $g): array => $g->toArray(), $groups);

        return $this->jsonResponse($this->psr17Factory, ['success' => true, 'data' => $data]);
    }

    /**
     * Get single tax group (GET /api/v1/tax/groups/{id:\d+}).
     */
    public function detail(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard)) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $group = $this->taxService->getTaxGroup($id);

        if ($group === null) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => 'Tax group not found.'],
                404
            );
        }

        return $this->jsonResponse($this->psr17Factory, ['success' => true, 'data' => $group->toArray()]);
    }

    /**
     * Create new tax group (POST /api/v1/tax/groups).
     */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard, 'create');
        if ($denied !== null) {
            return $denied;
        }

        $body = (new RequestValidationService())->extractSanitizedBody($request);

        try {
            $dto = TaxGroupDto::fromArray($body);
            $saved = $this->taxService->saveTaxGroup($dto);

            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => true, 'data' => $saved->toArray()],
                201
            );
        } catch (Exception $e) {
            error_log('[TaxGroupsApiController] ' . $e->getMessage());
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => 'Failed to save tax group.'],
                400
            );
        }
    }

    /**
     * Update tax group (PUT /api/v1/tax/groups/{id:\d+}).
     */
    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $body = (new RequestValidationService())->extractSanitizedBody($request);

        try {
            $dto = TaxGroupDto::fromArray($body, $id);
            $saved = $this->taxService->saveTaxGroup($dto);

            return $this->jsonResponse($this->psr17Factory, ['success' => true, 'data' => $saved->toArray()]);
        } catch (Exception $e) {
            error_log('[TaxGroupsApiController] ' . $e->getMessage());
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => 'Failed to save tax group.'],
                400
            );
        }
    }

    /**
     * Delete tax group (DELETE /api/v1/tax/groups/{id:\d+}).
     */
    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard, 'delete');
        if ($denied !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $success = $this->taxService->deleteTaxGroup($id);

        return $this->jsonResponse($this->psr17Factory, ['success' => $success]);
    }
}
