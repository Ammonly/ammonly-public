<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Modules\Panel\Finance\Taxes\Application\DTO\TaxRateDto;
use App\Modules\Panel\Finance\Taxes\Application\Service\TaxApplicationService;
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;

/**
 * REST API controller for managing tax rates.
 */
final readonly class TaxRatesApiController
{
    use ApiResponseTrait;
    use TaxApiAuthorizationTrait;

    private RequestValidationService $validationService;

    /**
     * TaxRatesApiController constructor.
     */
    public function __construct(
        private TaxApplicationService $taxService,
        private Psr17Factory $psr17Factory,
        ?RequestValidationService $validationService = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * List all tax rates (GET /api/v1/tax/rates).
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
        if (!empty($params['tax_status'])) {
            $filters['tax_status'] = (string) $params['tax_status'];
        }
        if (!empty($params['tax_class'])) {
            $filters['tax_class'] = (string) $params['tax_class'];
        }
        if (!empty($params['country_code'])) {
            $filters['country_code'] = (string) $params['country_code'];
        }

        $rates = $this->taxService->getTaxRates($filters);
        $data = array_map(static fn(TaxRate $r): array => $r->toArray(), $rates);

        return $this->jsonResponse($this->psr17Factory, ['success' => true, 'data' => $data]);
    }

    /**
     * Get single tax rate (GET /api/v1/tax/rates/{id:\d+}).
     */
    public function detail(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard)) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $rate = $this->taxService->getTaxRate($id);

        if ($rate === null) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => 'Tax rate not found.'],
                404
            );
        }

        return $this->jsonResponse($this->psr17Factory, ['success' => true, 'data' => $rate->toArray()]);
    }

    /**
     * Create new tax rate (POST /api/v1/tax/rates).
     */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard, 'create');
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validationService->validateRequest($request, TaxRateDto::class);
        if (!$validation->isValid) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => $validation->getFirstError() ?? 'Validation failed.'],
                400
            );
        }

        /** @var TaxRateDto $dto */
        $dto = $validation->dto;

        return $this->persistTaxRate($dto, 201, 'create', $this->resolveActorOwner($request));
    }

    /**
     * Update existing tax rate (PUT /api/v1/tax/rates/{id:\d+}).
     */
    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $validation = $this->validationService->validateRequest($request, TaxRateDto::class);
        if (!$validation->isValid) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => $validation->getFirstError() ?? 'Validation failed.'],
                400
            );
        }

        /** @var TaxRateDto $baseDto */
        $baseDto = $validation->dto;
        $dto = new TaxRateDto(
            id: $id,
            taxCode: $baseDto->taxCode,
            taxName: $baseDto->taxName,
            ratePercent: $baseDto->ratePercent,
            calculationMode: $baseDto->calculationMode,
            taxStatus: $baseDto->taxStatus,
            legalExemptionNote: $baseDto->legalExemptionNote,
            fiscalCode: $baseDto->fiscalCode,
            isDefault: $baseDto->isDefault,
            isActive: $baseDto->isActive,
            taxClass: $baseDto->taxClass,
            countryCode: $baseDto->countryCode,
        );

        return $this->persistTaxRate($dto, 200, 'update', $this->resolveActorOwner($request));
    }

    private function persistTaxRate(TaxRateDto $dto, int $successStatus, string $op, int $owner = 1): ResponseInterface
    {
        try {
            $saved = $this->taxService->saveTaxRate($dto, $owner);

            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => true, 'data' => $saved->toArray()],
                $successStatus
            );
        } catch (Exception $e) {
            error_log("[TaxRatesApiController::{$op}] " . $e->getMessage());

            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => 'Failed to save tax rate.'],
                400
            );
        }
    }

    /**
     * Delete tax rate (DELETE /api/v1/tax/rates/{id:\d+}).
     */
    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard, 'delete');
        if ($denied !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $success = $this->taxService->deleteTaxRate($id);

        return $this->jsonResponse($this->psr17Factory, ['success' => $success]);
    }

    private function resolveActorOwner(ServerRequestInterface $request): int
    {
        $ctx = $request->getAttribute('permission_context')
            ?? $request->getAttribute(\App\Core\Engine\Domain\Model\PermissionContext::class);

        return ($ctx instanceof \App\Core\Engine\Domain\Model\PermissionContext && $ctx->actorUserId > 0)
            ? $ctx->actorUserId
            : 1;
    }
}
