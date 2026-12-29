<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\ConversionOptionsPayloadDto;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Service\RecordConversionPipelineServiceInterface;
use App\Core\Engine\Presentation\Http\ConversionHttpResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Web/HTMX controller converting CRM Inquiries into Sales Opportunities.
 */
final readonly class InquiriesConversionWebController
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

    public function convertToOpportunity(ServerRequestInterface $request, int $inquiryId = 0): ResponseInterface
    {
        $resolvedId = $inquiryId > 0 ? $inquiryId : (int) ($request->getAttribute('inquiryId') ?? 0);
        $validation = $resolvedId > 0
            ? $this->validationService->validateRequest($request, ConversionOptionsPayloadDto::class)
            : null;
        if ($resolvedId <= 0 || $validation === null || !$validation->isValid()) {
            $status = $resolvedId <= 0 ? 400 : 422;
            $message = $resolvedId <= 0 ? 'Invalid inquiry ID.' : 'Validation failed.';

            return $this->responder->jsonError($message, $status);
        }

        $optionsDto = $validation->getDto();
        $payload = $optionsDto instanceof ConversionOptionsPayloadDto
            ? $optionsDto
            : new ConversionOptionsPayloadDto();

        try {
            $context = $this->contextFactory->createFromRequest($request);
            $result = $this->conversionPipeline->convert(
                $payload->toConversionRequest('inquiries', $resolvedId, 'opportunities'),
                $context
            );

            return $this->responder->buildWebSuccess($request, $result);
        } catch (Exception $e) {
            return $this->responder->fromException($e);
        }
    }
}
