<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Security\Http\ClientIpResolver;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsB2bLeadModalSubmitDto;
use App\Modules\Cms\Start\Settings\Presentation\Web\CmsPrivacyHttpResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Storefront Web & HTMX Controller handling Modal B2B Lead & Partner Inquiry submissions
 * (`POST /shop/lead-inquiry/submit`), backed by unified `CmsFormSubmissionIntakeService` (`#146 cms_forms`).
 *
 * @package App\Modules\Cms\Start\Forms\Presentation\Web
 */
final readonly class CmsB2bLeadModalWebController
{
    public function __construct(
        private CmsFormSubmissionIntakeService $intakeService,
        private CmsPrivacyHttpResponder $responder,
        private RequestValidationService $validator = new RequestValidationService(),
        private ?CmsConfigService $configService = null,
    ) {
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validator->validateRequest($request, CmsB2bLeadModalSubmitDto::class);
        $rawDto = $validation->getDto() instanceof CmsB2bLeadModalSubmitDto ? $validation->getDto() : null;
        if ($rawDto !== null && trim($rawDto->websiteUrl) !== '') {
            return $this->renderFeedback($request, true, 'b2b_lead_submitted_msg', 200);
        }
        if (!$validation->isValid() || $rawDto === null || !$rawDto->isPrivacyAccepted()) {
            $errKey = ($validation->isValid() && $rawDto !== null)
                ? 'b2b_lead_privacy_required_msg'
                : 'b2b_lead_validation_failed_msg';

            return $this->renderFeedback($request, false, $errKey, 422);
        }

        return $this->processValidatedLead($request, $rawDto);
    }

    private function processValidatedLead(
        ServerRequestInterface $request,
        CmsB2bLeadModalSubmitDto $dto,
    ): ResponseInterface {
        [$schema, $cmsDto] = $dto->toCmsFormSchemaAndSubmitDto();
        $customerId = $this->responder->resolveCustomerId($request);
        $outcome = $this->intakeService->submit($schema, $cmsDto, [
            'locale'        => $this->resolveLocale($request, $dto->languageCode),
            'client_ip'     => ClientIpResolver::fromEnvironment()->resolve($request),
            'user_agent'    => trim($request->getHeaderLine('User-Agent')) ?: null,
            'actor_user_id' => ($customerId !== null && $customerId > 0) ? $customerId : 1,
            'source'        => 'b2b_lead_modal',
        ]);

        if (!$outcome['accepted']) {
            $errKey = isset($outcome['errors']['pow_payload'])
                ? 'newsletter_pow_failed_msg'
                : 'b2b_lead_validation_failed_msg';

            return $this->renderFeedback($request, false, $errKey, (int) ($outcome['http_status'] ?? 422));
        }

        return $this->renderFeedback($request, true, 'b2b_lead_submitted_msg', 200);
    }

    private function renderFeedback(
        ServerRequestInterface $request,
        bool $accepted,
        string $messageKey,
        int $status,
    ): ResponseInterface {
        $isHtmx = strtolower($request->getHeaderLine('HX-Request')) === 'true';
        if ($isHtmx) {
            return $this->responder->renderHtml($request, 'cms/leads/_lead_submit_result.twig', [
                'accepted'    => $accepted,
                'message_key' => $messageKey,
            ], $status);
        }

        return $this->responder->json(['accepted' => $accepted, 'message_key' => $messageKey], $status);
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
