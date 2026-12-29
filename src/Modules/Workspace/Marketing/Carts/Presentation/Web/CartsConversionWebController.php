<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Carts\Presentation\Web;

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
 * Web/HTMX controller converting CRM Carts into Opportunities, Quotes, or Orders.
 */
final readonly class CartsConversionWebController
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

    public function convert(
        ServerRequestInterface $request,
        int $cartId = 0,
        string $target = ''
    ): ResponseInterface {
        $resolvedId = $cartId > 0 ? $cartId : (int) ($request->getAttribute('cartId') ?? 0);
        $rawTarget = $target !== '' ? $target : (string) ($request->getAttribute('target') ?? '');
        $normalizedTarget = $this->responder->normalizeCartTarget($rawTarget);

        if ($resolvedId <= 0 || $normalizedTarget === null) {
            return $this->responder->jsonError('Invalid cart conversion target or ID.', 400);
        }

        $validation = $this->validationService->validateRequest($request, ConversionOptionsPayloadDto::class);
        $optionsDto = $validation->getDto();
        $payload = $optionsDto instanceof ConversionOptionsPayloadDto
            ? $optionsDto
            : new ConversionOptionsPayloadDto();

        try {
            $context = $this->contextFactory->createFromRequest($request);
            $result = $this->conversionPipeline->convert(
                $payload->toConversionRequest('carts', $resolvedId, $normalizedTarget),
                $context
            );

            return $this->responder->buildWebSuccess($request, $result);
        } catch (Exception $e) {
            return $this->responder->fromException($e);
        }
    }
}
