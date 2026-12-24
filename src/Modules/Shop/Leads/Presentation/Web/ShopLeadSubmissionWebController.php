<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Leads\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Http\ClientIpResolver;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Leads\Application\DTO\ShopLeadSubmissionDto;
use App\Modules\Shop\Leads\Application\Service\ShopLeadSubmissionService;
use App\Modules\Shop\Privacy\Presentation\Web\ShopPrivacyHttpResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Storefront Web & HTMX controller handling Modal B2B Lead & Partner Inquiry submissions
 * (`POST /shop/lead-inquiry/submit`).
 *
 * @package App\Modules\Shop\Leads\Presentation\Web
 */
final readonly class ShopLeadSubmissionWebController
{
    public function __construct(
        private ShopLeadSubmissionService $leadService,
        private ShopPrivacyHttpResponder $responder,
        private RequestValidationService $validator = new RequestValidationService(),
        private ?PowChallengeService $powChallengeService = null,
        private bool $enforcePow = false,
        private ?StorefrontConfigService $configService = null,
    ) {
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validator->validateRequest($request, ShopLeadSubmissionDto::class);
        $dto = $validation->isValid() && $validation->getDto() instanceof ShopLeadSubmissionDto
            ? $validation->getDto()
            : null;
        $rawDto = $validation->getDto() instanceof ShopLeadSubmissionDto ? $validation->getDto() : null;

        if ($rawDto !== null && trim($rawDto->websiteUrl) !== '') {
            return $this->renderFeedback($request, true, 'b2b_lead_submitted_msg', 200);
        }

        $errorKey = $this->resolveValidationError($dto);
        if ($errorKey !== null || $dto === null) {
            $msgKey = $errorKey !== null ? $errorKey : 'b2b_lead_validation_failed_msg';

            return $this->renderFeedback($request, false, $msgKey, 422);
        }

        $locale = $this->resolveLocale($request, $dto->languageCode);
        $clientIp = ClientIpResolver::fromEnvironment()->resolve($request);
        $ua = trim($request->getHeaderLine('User-Agent')) ?: null;

        $this->leadService->submitLead(
            $dto,
            $locale,
            $clientIp,
            $request->getUri()->getHost(),
            $this->responder->resolveCustomerId($request),
            $ua
        );

        return $this->renderFeedback($request, true, 'b2b_lead_submitted_msg', 200);
    }

    private function resolveValidationError(?ShopLeadSubmissionDto $dto): ?string
    {
        if ($dto === null) {
            return 'b2b_lead_validation_failed_msg';
        }
        if (!$dto->isPrivacyAccepted()) {
            return 'b2b_lead_privacy_required_msg';
        }

        return !$this->verifyOptionalPow($dto->powPayload) ? 'newsletter_pow_failed_msg' : null;
    }

    private function renderFeedback(
        ServerRequestInterface $request,
        bool $accepted,
        string $messageKey,
        int $status,
    ): ResponseInterface {
        $isHtmx = strtolower($request->getHeaderLine('HX-Request')) === 'true';
        if ($isHtmx) {
            return $this->responder->renderHtml($request, 'shop/leads/_lead_submit_result.twig', [
                'accepted'    => $accepted,
                'message_key' => $messageKey,
            ], $status);
        }

        return $this->responder->json(['accepted' => $accepted, 'message_key' => $messageKey], $status);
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
