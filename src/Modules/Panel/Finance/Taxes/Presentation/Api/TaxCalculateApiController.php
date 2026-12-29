<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Modules\Panel\Finance\Taxes\Application\DTO\CalculateDocumentRequest;
use App\Modules\Panel\Finance\Taxes\Application\Service\TaxApplicationService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;

/**
 * REST API controller for document tax calculations and simulations.
 */
final readonly class TaxCalculateApiController
{
    use ApiResponseTrait;
    use TaxApiAuthorizationTrait;

    /**
     * TaxCalculateApiController constructor.
     */
    public function __construct(
        private TaxApplicationService $taxService,
        private Psr17Factory $psr17Factory,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Calculate and return document tax breakdown (POST /api/v1/tax/calculate).
     */
    public function calculate(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorizeTaxRequest($request, $this->psr17Factory, $this->permissionGuard)) !== null) {
            return $denied;
        }

        $body = (new RequestValidationService())->extractSanitizedBody($request);

        try {
            $dto = CalculateDocumentRequest::fromArray($body);
            $summary = $this->taxService->calculateDocument($dto);

            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => true, 'data' => $summary->toArray()]
            );
        } catch (Exception $e) {
            error_log('[TaxCalculateApiController::calculate] ' . $e->getMessage());
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => 'Invalid tax calculation request.'],
                400
            );
        }
    }

    /**
     * Simulate tax outcome for diagnostic/preview purposes (POST /api/v1/tax/simulate).
     */
    public function simulate(ServerRequestInterface $request): ResponseInterface
    {
        return $this->calculate($request);
    }
}
