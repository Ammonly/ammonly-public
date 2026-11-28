<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\ConversionOptionsPayloadDto;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Service\RecordConversionPipelineServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Http\ConversionHttpResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Versioned REST API v1 controller converting Inquiries and Carts into CRM sales records.
 */
final readonly class SalesConversionApiController
{
    private ConversionHttpResponder $responder;

    public function __construct(
        private RecordConversionPipelineServiceInterface $conversionPipeline,
        private PermissionContextFactory $contextFactory,
        ResponseFactoryInterface $responseFactory,
        private RequestValidationService $validationService = new RequestValidationService(),
        ?ConversionHttpResponder $responder = null,
    ) {
        $this->responder = $responder ?? new ConversionHttpResponder($responseFactory);
    }

    public function convertInquiryToOpportunity(
        ServerRequestInterface $request,
        int $inquiryId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($inquiryId <= 0) {
            return $this->responder->jsonError('Invalid inquiry ID.', 400);
        }

        return $this->executeConversion($request, 'inquiries', $inquiryId, 'opportunities', $context);
    }

    public function convertCart(
        ServerRequestInterface $request,
        int $cartId,
        string $target,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $normalizedTarget = $this->responder->normalizeCartTarget($target);
        if ($cartId <= 0 || $normalizedTarget === null) {
            return $this->responder->jsonError('Invalid cart ID or conversion target.', 400);
        }

        return $this->executeConversion($request, 'carts', $cartId, $normalizedTarget, $context);
    }

    private function executeConversion(
        ServerRequestInterface $request,
        string $sourceModule,
        int $sourceId,
        string $targetModule,
        ?PermissionContext $context
    ): ResponseInterface {
        $ctx = $context ?? $this->contextFactory->createFromRequest($request);
        if (!$ctx->isAuthenticated()) {
            return $this->responder->jsonError('Authentication required.', 401);
        }

        $validation = $this->validationService->validateRequest($request, ConversionOptionsPayloadDto::class);
        $optionsDto = $validation->getDto();
        $payload = $optionsDto instanceof ConversionOptionsPayloadDto
            ? $optionsDto
            : new ConversionOptionsPayloadDto();

        try {
            $result = $this->conversionPipeline->convert(
                $payload->toConversionRequest($sourceModule, $sourceId, $targetModule),
                $ctx
            );

            return $this->responder->buildApiSuccess($result);
        } catch (Exception $e) {
            return $this->responder->fromException($e);
        }
    }
}
