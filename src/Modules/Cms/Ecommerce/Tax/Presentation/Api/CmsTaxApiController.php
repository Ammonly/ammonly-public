<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Tax\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Modules\Cms\Ecommerce\Tax\Application\DTO\CmsTaxCalculationRequestDto;
use App\Modules\Cms\Ecommerce\Tax\Application\DTO\CmsViesVerifyRequestDto;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsTaxDeterminationService;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\ViesVatValidator;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dedicated REST API controller for storefront tax recalculations and VIES reverse-charge checks.
 *
 * Implements strict principle of least privilege: zero generic CRUD, strictly scoped calculations.
 *
 * @package App\Modules\Cms\Ecommerce\Tax\Presentation\Api
 */
final readonly class CmsTaxApiController
{
    use ApiResponseTrait;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CmsTaxDeterminationService $taxService = new CmsTaxDeterminationService(),
        private ViesVatValidator $viesValidator = new ViesVatValidator(),
        private RequestValidationService $validationService = new RequestValidationService()
    ) {
    }

    /**
     * Calculates tax rates, reverse-charge applicability, and totals for cart items.
     *
     * POST /api/v1/cms/tax/calculate
     */
    public function calculate(ServerRequestInterface $request): ResponseInterface
    {
        $valResult = $this->validationService->validateRequest($request, CmsTaxCalculationRequestDto::class);
        if (!$valResult->isValid) {
            $msg = $valResult->getFirstError() ?? 'Invalid tax calculation payload.';
            return $this->jsonError($this->responseFactory, $msg, 400);
        }

        /** @var CmsTaxCalculationRequestDto $dto */
        $dto = $valResult->dto;
        $result = $this->taxService->calculate($dto);

        return $this->jsonSuccess($this->responseFactory, $result->toArray(), 200);
    }

    /**
     * Verifies VIES reverse-charge syntax and country eligibility.
     *
     * POST /api/v1/cms/vat/verify-vies
     */
    public function verifyVies(ServerRequestInterface $request): ResponseInterface
    {
        $valResult = $this->validationService->validateRequest($request, CmsViesVerifyRequestDto::class);
        if (!$valResult->isValid) {
            $msg = $valResult->getFirstError() ?? 'Invalid VIES verification payload.';
            return $this->jsonError($this->responseFactory, $msg, 422);
        }

        /** @var CmsViesVerifyRequestDto $dto */
        $dto = $valResult->dto;
        $originCountry = $this->taxService->resolveSellerOriginCountry();
        $isEligible = $this->viesValidator->isEligibleForReverseCharge(
            $dto->vatId,
            $dto->countryCode,
            $originCountry
        );
        $isEu = $this->viesValidator->isEuCountry($dto->countryCode);

        return $this->jsonSuccess($this->responseFactory, [
            'is_eligible_reverse_charge' => $isEligible,
            'is_eu_country'              => $isEu,
            'country_code'               => $dto->countryCode,
        ], 200);
    }
}
