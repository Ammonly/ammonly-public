<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\BrowserExtension\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Service\AiVisionExtractionService;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\BrowserExtension\Application\DTO\{
    BrowserExtensionAiEnrichRequestDto,
    BrowserExtensionVisionOcrRequestDto,
};
use App\Modules\User\BrowserExtension\Application\Service\BrowserExtensionAiEnricherService;
use App\Modules\User\BrowserExtension\Domain\Repository\BrowserExtensionPairingRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};

/**
 * Session-only REST API controller for Browser Extension AI Copilot synergy endpoints:
 * - `POST /api/v1/user/browser-extension/ai-enrich` (Batch AI mapping + NIP registry + BOLA match)
 * - `POST /api/v1/user/browser-extension/vision-ocr` (Multimodal Vision OCR for cropped screen snips)
 *
 * @package App\Modules\User\BrowserExtension\Presentation\Api
 */
final readonly class BrowserExtensionAiApiController
{
    use ApiResponseTrait;

    private const string HEADER_CACHE_CONTROL = 'Cache-Control';
    private const string NO_STORE = 'no-store, no-cache, must-revalidate, private';
    private const string ERR_NOT_FOUND = 'Paired browser extension not found.';
    private const string ERR_VALIDATION = 'Validation failed.';

    private RequestValidationService $validator;

    public function __construct(
        private BrowserExtensionSessionAuthorizer $authorizer,
        private BrowserExtensionPairingRepositoryInterface $pairingRepository,
        private BrowserExtensionAiEnricherService $enricherService,
        private AiVisionExtractionService $visionService,
        private ResponseFactoryInterface $factory,
        ?RequestValidationService $validator = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function enrichBatch(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, , $denied] = $this->authorizer->authorize($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->factory, BrowserExtensionSessionAuthorizer::ERR_FORBIDDEN, 403);
        }

        $val = $this->validator->validateRequest($request, BrowserExtensionAiEnrichRequestDto::class);
        if (!$val->isValid() || !$val->dto instanceof BrowserExtensionAiEnrichRequestDto) {
            return $this->jsonError($this->factory, self::ERR_VALIDATION, 422, $val->getErrors());
        }
        $this->authorizer->releaseSessionLock();

        return $this->executeEnrich($ctx, $val->dto, $request->getHeaderLine('X-Request-ID'));
    }

    public function extractVisionOcr(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, , $denied] = $this->authorizer->authorize($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->factory, BrowserExtensionSessionAuthorizer::ERR_FORBIDDEN, 403);
        }

        $val = $this->validator->validateRequest($request, BrowserExtensionVisionOcrRequestDto::class);
        if (!$val->isValid() || !$val->dto instanceof BrowserExtensionVisionOcrRequestDto) {
            return $this->jsonError($this->factory, self::ERR_VALIDATION, 422, $val->getErrors());
        }
        $this->authorizer->releaseSessionLock();

        return $this->executeVision($ctx, $val->dto, $request->getHeaderLine('X-Request-ID'));
    }

    private function executeEnrich(
        PermissionContext $ctx,
        BrowserExtensionAiEnrichRequestDto $dto,
        string $requestId,
    ): ResponseInterface {
        $pairing = $this->pairingRepository->findActiveByUserAndPairingId($ctx->actorUserId, $dto->pairing_id);
        if ($pairing === null) {
            return $this->jsonError($this->factory, self::ERR_NOT_FOUND, 404);
        }

        try {
            $tier = AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::crm();
            $outcome = $this->enricherService->enrichBatch(
                $tier,
                $ctx,
                $dto->items,
                $dto->locale,
                $dto->ai_user_id,
                $requestId
            );

            return $this->jsonSuccess($this->factory, $outcome)
                ->withHeader(self::HEADER_CACHE_CONTROL, self::NO_STORE);
        } catch (AiCopilotException $e) {
            return $this->jsonError($this->factory, $e->getMessage(), $e->httpStatus);
        }
    }

    private function executeVision(
        PermissionContext $ctx,
        BrowserExtensionVisionOcrRequestDto $dto,
        string $requestId,
    ): ResponseInterface {
        $pairing = $this->pairingRepository->findActiveByUserAndPairingId($ctx->actorUserId, $dto->pairing_id);
        if ($pairing === null) {
            return $this->jsonError($this->factory, self::ERR_NOT_FOUND, 404);
        }

        try {
            $tier = AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::crm();
            $extracted = $this->visionService->extractFromImage(
                $tier,
                $ctx,
                $dto->image_base64,
                $dto->mime_type,
                $dto->locale,
                $dto->ai_user_id,
                $requestId
            );

            return $this->jsonSuccess($this->factory, $extracted)
                ->withHeader(self::HEADER_CACHE_CONTROL, self::NO_STORE);
        } catch (AiCopilotException $e) {
            return $this->jsonError($this->factory, $e->getMessage(), $e->httpStatus);
        }
    }
}
