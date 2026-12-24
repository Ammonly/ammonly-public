<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Leads\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Presentation\Controller\AbstractTierApiController;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Domain\Model\WriteOnlyIntakeReceipt;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Leads\Application\DTO\ShopLeadSubmissionDto;
use App\Modules\Shop\Leads\Application\Service\ShopLeadSubmissionService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Storefront Guest-Plane REST API Controller for Modal B2B Lead & Partner Inquiry submissions.
 *
 * Endpoint:
 * - `POST /api/v1/shop/lead-inquiry/submit`
 *
 * @package App\Modules\Shop\Leads\Presentation\Api
 */
final readonly class ShopLeadSubmissionApiController extends AbstractTierApiController
{
    public function __construct(
        ResponseFactoryInterface $responseFactory,
        private ShopLeadSubmissionService $leadService,
        private ?StorefrontConfigService $configService = null,
        private ?PowChallengeService $powChallengeService = null,
        private bool $enforcePow = false,
        private ?TierResidencyPolicy $residencyPolicy = null,
    ) {
        parent::__construct($responseFactory);
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validateDto($request, ShopLeadSubmissionDto::class);
        $rawDto = $validation->dto instanceof ShopLeadSubmissionDto ? $validation->dto : null;
        if ($rawDto !== null && trim($rawDto->websiteUrl) !== '') {
            return $this->jsonSuccess($this->responseFactory, WriteOnlyIntakeReceipt::publicAcknowledgement());
        }

        $validationError = $this->resolveValidationError($validation->isValid, $validation->errors, $rawDto);
        if ($validationError !== null || !$rawDto instanceof ShopLeadSubmissionDto) {
            return $validationError ?? $this->jsonError($this->responseFactory, 'Invalid payload.', 422);
        }

        $result = $this->leadService->submitLead(
            $rawDto,
            $this->resolveLocale($request, $rawDto->languageCode),
            $this->resolveClientIp($request),
            $request->getUri()->getHost(),
            null,
            trim($request->getHeaderLine('User-Agent')) ?: null
        );
        $responsePayload = ($this->residencyPolicy?->isOnDemandTier(AppTier::shop()) === true)
            ? WriteOnlyIntakeReceipt::publicAcknowledgement()
            : [
                'accepted'   => $result['accepted'],
                'lead_id'    => $result['lead_id'],
                'event_uuid' => $result['event_uuid'],
            ];

        return $this->jsonSuccess($this->responseFactory, $responsePayload, 201);
    }

    /** @param array<string, mixed> $errors */
    private function resolveValidationError(
        bool $isValid,
        array $errors,
        ?ShopLeadSubmissionDto $dto,
    ): ?ResponseInterface {
        if (!$isValid || $dto === null) {
            return $this->jsonError($this->responseFactory, 'Invalid B2B lead submission payload.', 422, $errors);
        }
        if (!$dto->isPrivacyAccepted()) {
            return $this->jsonError(
                $this->responseFactory,
                'Privacy Policy acknowledgement is required.',
                422,
                ['privacy_accepted' => ['Privacy Policy acknowledgement is required.']]
            );
        }

        return !$this->verifyOptionalPow($dto->powPayload)
            ? $this->jsonError($this->responseFactory, 'Proof-of-Work challenge verification failed.', 422)
            : null;
    }

    private function verifyOptionalPow(string $powPayload): bool
    {
        if ($this->powChallengeService === null) {
            return true;
        }

        return $powPayload === '' ? !$this->enforcePow : $this->powChallengeService->verifySolution($powPayload);
    }

    private function resolveLocale(ServerRequestInterface $request, string $dtoLanguageCode = ''): string
    {
        $allowed = $this->configService?->allowedLocales() ?? ['en', 'pl'];
        foreach ([$dtoLanguageCode, (string) ($request->getAttribute('storefront_locale') ?? '')] as $candidate) {
            $clean = strtolower(substr(trim($candidate), 0, 2));
            if ($clean !== '' && in_array($clean, $allowed, true)) {
                return $clean;
            }
        }
        $accept = trim($request->getHeaderLine('Accept-Language'));
        if ($accept !== '' && preg_match('/^([a-zA-Z]{2})(?:[-_,;]|$)/', $accept, $m) === 1) {
            $browserLang = strtolower($m[1]);
            if (in_array($browserLang, $allowed, true)) {
                return $browserLang;
            }
        }

        return $this->configService?->defaultLocale() ?? 'en';
    }
}
