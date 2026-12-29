<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Http\ClientIpResolver;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterSubscribeDto;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterTokenActionDto;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterUnsubscribeRequestDto;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterService;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterUnsubscribeService;
use App\Modules\Cms\Start\Settings\Presentation\Web\CmsPrivacyHttpResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Storefront Newsletter Web & HTMX controller (Double Opt-In 24h, scanner-safe GET/POST confirmation,
 * public unsubscribe + category preference management, and RFC 8058 One-Click Unsubscribe).
 *
 * @package App\Modules\Cms\Start\Forms\Presentation\Web
 */
final readonly class CmsNewsletterWebController
{
    private const string TPL_CONFIRM = 'cms/newsletter/confirm.twig';
    private const string TPL_UNSUBSCRIBE = 'cms/newsletter/unsubscribe.twig';
    private const string TPL_PREFERENCES = 'cms/newsletter/preferences.twig';

    public function __construct(
        private CmsNewsletterService $newsletterService,
        private CmsNewsletterUnsubscribeService $unsubscribeService,
        private CmsPrivacyHttpResponder $responder,
        private RequestValidationService $validator = new RequestValidationService(),
        private ?PowChallengeService $powChallengeService = null,
        private bool $enforcePow = false,
        private ?CmsConfigService $configService = null,
    ) {
    }

    public function subscribe(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validator->validateRequest($request, CmsNewsletterSubscribeDto::class);
        $dto = $validation->isValid && $validation->dto instanceof CmsNewsletterSubscribeDto ? $validation->dto : null;
        $cleanCampaigns = $dto?->sanitizedCampaigns() ?? [];
        $errorKey = match (true) {
            $dto === null || !$dto->validateViaFieldEngine()->isValid => 'newsletter_invalid_email_msg',
            $cleanCampaigns === []                                    => 'newsletter_consent_required_msg',
            !$this->verifyOptionalPow($dto->powPayload)               => 'newsletter_pow_failed_msg',
            default                                                   => null,
        };
        if ($errorKey !== null || $dto === null) {
            return $this->renderSubscribeFeedback($request, false, $errorKey, 422);
        }

        // GDPR Art. 7: never fall back to a default campaign without an explicit opt-in from the public form.
        $dto->campaigns = $cleanCampaigns;
        $dto->categories = $cleanCampaigns;
        $locale = $this->resolveLocale($request, $dto->languageCode);
        $ua = trim($request->getHeaderLine('User-Agent')) ?: null;
        $this->newsletterService->requestSubscription(
            $dto,
            $locale,
            $this->resolveClientIp($request),
            $request->getUri()->getHost(),
            $this->responder->resolveCustomerId($request),
            $ua
        );

        return $this->renderSubscribeFeedback($request, true, 'newsletter_doi_sent_anti_enum_msg', 200);
    }

    public function confirmPage(ServerRequestInterface $request): ResponseInterface
    {
        $this->responder->ensureSessionActive();
        $token = trim((string) ($request->getQueryParams()['token'] ?? ''));
        $locale = $this->resolveLocale($request);
        $inspection = $this->newsletterService->inspectDoiToken($token, $locale);

        return $this->responder->renderHtml($request, self::TPL_CONFIRM, [
            'token'       => $token,
            'inspection'  => $inspection,
            'confirmed'   => false,
            'submit_done' => false,
        ]);
    }

    public function confirmSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $this->responder->ensureSessionActive();
        $validation = $this->validator->validateRequest($request, CmsNewsletterTokenActionDto::class);
        if (!$validation->isValid) {
            return $this->responder->renderHtml($request, self::TPL_CONFIRM, [
                'token'       => '',
                'inspection'  => ['valid' => false, 'reason' => 'invalid', 'masked_email' => '', 'categories' => []],
                'confirmed'   => false,
                'submit_done' => true,
            ], 422);
        }

        /** @var CmsNewsletterTokenActionDto $dto */
        $dto = $validation->dto;
        $result = $this->newsletterService->confirmDoiToken(
            $dto->token,
            $this->resolveClientIp($request),
            $this->responder->resolveCustomerId($request),
            trim($request->getHeaderLine('User-Agent')) ?: null
        );

        return $this->responder->renderHtml($request, self::TPL_CONFIRM, [
            'token'       => '',
            'inspection'  => [
                'valid' => $result['confirmed'], 'reason' => 'ok', 'masked_email' => '', 'categories' => [],
            ],
            'confirmed'   => $result['confirmed'],
            'submit_done' => true,
        ], $result['confirmed'] ? 200 : 410);
    }

    public function unsubscribePage(ServerRequestInterface $request): ResponseInterface
    {
        $this->responder->ensureSessionActive();

        return $this->responder->renderHtml($request, self::TPL_UNSUBSCRIBE, [
            'submitted'     => false,
            'error_key'     => null,
            'pow_challenge' => $this->powChallengeService?->createChallenge(),
        ]);
    }

    public function unsubscribeSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $this->responder->ensureSessionActive();
        $validation = $this->validator->validateRequest($request, CmsNewsletterUnsubscribeRequestDto::class);
        if (!$validation->isValid) {
            return $this->responder->renderHtml($request, self::TPL_UNSUBSCRIBE, [
                'submitted'     => false,
                'error_key'     => 'newsletter_invalid_email_msg',
                'pow_challenge' => $this->powChallengeService?->createChallenge(),
            ], 422);
        }

        /** @var CmsNewsletterUnsubscribeRequestDto $dto */
        $dto = $validation->dto;
        if (!$this->verifyOptionalPow($dto->powPayload)) {
            return $this->responder->renderHtml($request, self::TPL_UNSUBSCRIBE, [
                'submitted'     => false,
                'error_key'     => 'newsletter_pow_failed_msg',
                'pow_challenge' => $this->powChallengeService?->createChallenge(),
            ], 422);
        }

        $this->unsubscribeService->requestUnsubscribeLink(
            $dto,
            $this->resolveLocale($request),
            $this->resolveClientIp($request),
            $request->getUri()->getHost()
        );

        return $this->responder->renderHtml($request, self::TPL_UNSUBSCRIBE, [
            'submitted'     => true,
            'error_key'     => null,
            'pow_challenge' => null,
        ]);
    }

    public function unsubscribeConfirmPage(ServerRequestInterface $request): ResponseInterface
    {
        $this->responder->ensureSessionActive();
        $token = trim((string) ($request->getQueryParams()['token'] ?? ''));
        $inspection = $this->unsubscribeService->inspectUnsubscribeToken($token, $this->resolveLocale($request));

        return $this->responder->renderHtml($request, self::TPL_PREFERENCES, [
            'token'       => $token,
            'inspection'  => $inspection,
            'submit_done' => false,
            'result'      => null,
        ]);
    }

    public function unsubscribeConfirmSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $this->responder->ensureSessionActive();
        $validation = $this->validator->validateRequest($request, CmsNewsletterTokenActionDto::class);
        if (!$validation->isValid) {
            return $this->responder->renderHtml($request, self::TPL_PREFERENCES, [
                'token'       => '',
                'inspection'  => ['valid' => false, 'masked_email' => '', 'active_categories' => []],
                'submit_done' => true,
                'result'      => ['updated' => false, 'status' => 'invalid', 'remaining_categories' => []],
            ], 422);
        }

        /** @var CmsNewsletterTokenActionDto $dto */
        $dto = $validation->dto;
        $result = $this->unsubscribeService->confirmUnsubscribeToken(
            $dto,
            $this->resolveClientIp($request),
            trim($request->getHeaderLine('User-Agent')) ?: null
        );

        return $this->responder->renderHtml($request, self::TPL_PREFERENCES, [
            'token'       => '',
            'inspection'  => ['valid' => $result['updated'], 'masked_email' => '', 'active_categories' => []],
            'submit_done' => true,
            'result'      => $result,
        ], $result['updated'] ? 200 : 410);
    }

    /**
     * RFC 8058 Gmail / Yahoo `POST /shop/newsletter/one-click-unsubscribe?token=...`
     * with body `List-Unsubscribe=One-Click`. Returns direct `200 OK` without redirect.
     */
    public function oneClickUnsubscribe(ServerRequestInterface $request): ResponseInterface
    {
        $bodyArr = RequestValidationService::extractBody($request);
        $signedToken = trim((string) ($request->getQueryParams()['token'] ?? $bodyArr['token'] ?? ''));
        $flag = trim((string) ($bodyArr['List-Unsubscribe'] ?? ''));

        $ok = $this->unsubscribeService->handleOneClickUnsubscribe(
            $signedToken,
            $flag,
            $this->resolveClientIp($request),
            trim($request->getHeaderLine('User-Agent')) ?: null
        );

        return $this->responder->json(
            ['status' => $ok ? 'ok' : 'invalid_request'],
            $ok ? 200 : 400
        );
    }

    private function renderSubscribeFeedback(
        ServerRequestInterface $request,
        bool $accepted,
        string $messageKey,
        int $status
    ): ResponseInterface {
        $isHtmx = strtolower($request->getHeaderLine('HX-Request')) === 'true';
        if ($isHtmx) {
            return $this->responder->renderHtml($request, 'cms/newsletter/_subscribe_result.twig', [
                'accepted'    => $accepted,
                'message_key' => $messageKey,
            ], $status);
        }

        if ($this->responder->wantsJsonOrFragment($request)) {
            return $this->responder->json(['accepted' => $accepted, 'message_key' => $messageKey], $status);
        }

        return $this->responder->renderHtml($request, self::TPL_CONFIRM, [
            'token'          => '',
            'inspection'     => ['valid' => false, 'reason' => 'pending', 'masked_email' => '', 'categories' => []],
            'confirmed'      => false,
            'submit_done'    => false,
            'subscribe_sent' => $accepted,
            'message_key'    => $messageKey,
        ], $status);
    }

    private function resolveClientIp(ServerRequestInterface $request): string
    {
        return ClientIpResolver::fromEnvironment()->resolve($request);
    }

    private function verifyOptionalPow(string $powPayload): bool
    {
        if ($this->powChallengeService === null) {
            return true;
        }
        if ($powPayload === '') {
            return !$this->enforcePow;
        }

        return $this->powChallengeService->verifySolution($powPayload);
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

        return $this->configService?->newsletterDefaultLanguage() ?? 'en';
    }
}
