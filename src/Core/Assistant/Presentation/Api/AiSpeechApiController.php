<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\DTO\AiSpeechTranscribeDto;
use App\Core\Assistant\Application\Service\AiSpeechTranscriptionService;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Presentation REST API controller for AI Copilot Speech-to-Text (`POST /api/v1/ai/speech/transcribe`).
 *
 * Strictly enforces authenticated actor context, single-tier resolution, and DTO validation.
 *
 * @package App\Core\Assistant\Presentation\Api
 */
final readonly class AiSpeechApiController
{
    use ApiResponseTrait;

    public function __construct(
        private AiSpeechTranscriptionService $speechService,
        private ResponseFactoryInterface $factory,
        private RequestValidationService $validator = new RequestValidationService(),
    ) {
    }

    public function transcribe(ServerRequestInterface $req, PermissionContext $ctx): ResponseInterface
    {
        if (!$ctx->isAuthenticated()) {
            return $this->jsonError($this->factory, 'Authentication is required.', 401);
        }

        $validation = $this->validator->validateRequest($req, AiSpeechTranscribeDto::class);
        if (!$validation->isValid() || !$validation->getDto() instanceof AiSpeechTranscribeDto) {
            return $this->buildJsonResponse($this->factory, [
                'success' => false,
                'error'   => 'Validation failed.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }
        /** @var AiSpeechTranscribeDto $dto */
        $dto = $validation->getDto();

        return $this->executeSpeechTranscription($req, $ctx, $dto);
    }

    private function executeSpeechTranscription(
        ServerRequestInterface $req,
        PermissionContext $ctx,
        AiSpeechTranscribeDto $dto,
    ): ResponseInterface {
        try {
            $tier = $this->resolveCurrentTier($req, $ctx);
            $result = $this->speechService->transcribe(
                $tier,
                $ctx,
                $dto,
                $req->getHeaderLine('X-Request-ID')
            );

            return $this->buildJsonResponse($this->factory, [
                'success' => true,
                'data'    => $result,
            ]);
        } catch (AiCopilotException $e) {
            return $this->buildJsonResponse($this->factory, [
                'success'    => false,
                'error'      => $e->getMessage(),
                'error_code' => $e->errorCode,
            ], $e->httpStatus);
        }
    }

    private function resolveCurrentTier(ServerRequestInterface $req, PermissionContext $ctx): AppTier
    {
        $hdr = trim($req->getHeaderLine('X-App-Tier'));
        if ($hdr !== '') {
            $parsed = AppTier::tryFromProfile($hdr);
            if ($parsed !== null && ($parsed->tierId() === $ctx->actorTierId || $ctx->actorTierId === 1)) {
                return $parsed;
            }
        }

        return AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::panel();
    }
}
