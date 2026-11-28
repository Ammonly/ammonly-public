<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Tax\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Modules\Tax\Application\DTO\TaxRuleDto;
use App\Modules\Tax\Application\Service\TaxApplicationService;
use App\Modules\Tax\Domain\Model\TaxRule;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;

/**
 * REST API controller for managing tax determination rules.
 */
final readonly class TaxRulesApiController
{
    use ApiResponseTrait;
    use TaxApiAuthorizationTrait;

    /**
     * TaxRulesApiController constructor.
     */
    public function __construct(
        private TaxApplicationService $taxService,
        private Psr17Factory $psr17Factory,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * List all determination rules (GET /api/v1/tax/rules).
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

        $rules = $this->taxService->getTaxRules($filters);
        $data = array_map(static fn(TaxRule $r): array => $r->toArray(), $rules);

        return $this->jsonResponse($this->psr17Factory, ['success' => true, 'data' => $data]);
    }

    /**
     * Get single rule (GET /api/v1/tax/rules/{id:\d+}).
     */
    public function detail(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard)) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $rule = $this->taxService->getTaxRule($id);

        if ($rule === null) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => 'Tax rule not found.'],
                404
            );
        }

        return $this->jsonResponse($this->psr17Factory, ['success' => true, 'data' => $rule->toArray()]);
    }

    /**
     * Create determination rule (POST /api/v1/tax/rules).
     */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard, 'create');
        if ($denied !== null) {
            return $denied;
        }

        $body = $this->parseJsonBody($request);

        try {
            $dto = TaxRuleDto::fromArray($body);
            $saved = $this->taxService->saveTaxRule($dto);

            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => true, 'data' => $saved->toArray()],
                201
            );
        } catch (Exception $e) {
            error_log('[TaxRulesApiController] ' . $e->getMessage());
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => 'Failed to save tax rule.'],
                400
            );
        }
    }

    /**
     * Update determination rule (PUT /api/v1/tax/rules/{id:\d+}).
     */
    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $body = $this->parseJsonBody($request);

        try {
            $dto = TaxRuleDto::fromArray($body, $id);
            $saved = $this->taxService->saveTaxRule($dto);

            return $this->jsonResponse($this->psr17Factory, ['success' => true, 'data' => $saved->toArray()]);
        } catch (Exception $e) {
            error_log('[TaxRulesApiController] ' . $e->getMessage());
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => 'Failed to save tax rule.'],
                400
            );
        }
    }

    /**
     * Delete determination rule (DELETE /api/v1/tax/rules/{id:\d+}).
     */
    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard, 'delete');
        if ($denied !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $success = $this->taxService->deleteTaxRule($id);

        return $this->jsonResponse($this->psr17Factory, ['success' => $success]);
    }
}
