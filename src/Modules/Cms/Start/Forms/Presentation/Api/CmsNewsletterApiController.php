<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Presentation\Controller\AbstractTierApiController;
use App\Core\Security\Captcha\PowChallengeService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterSubscribeDto;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterTokenActionDto;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterUnsubscribeRequestDto;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterService;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterUnsubscribeService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Storefront Guest-Plane REST API Controller for Newsletter Double Opt-In & Unsubscribe.
 *
 * Endpoints:
 * - `POST /api/v1/cms/newsletter/subscribe`
 * - `POST /api/v1/cms/newsletter/confirm`
 * - `POST /api/v1/cms/newsletter/unsubscribe`
 *
 * @package App\Modules\Cms\Start\Forms\Presentation\Api
 */
final readonly class CmsNewsletterApiController extends AbstractTierApiController
{
    public function __construct(
        ResponseFactoryInterface $responseFactory,
        private CmsNewsletterService $newsletterService,
        private CmsNewsletterUnsubscribeService $unsubscribeService,
        private ?CmsConfigService $configService = null,
        private ?PowChallengeService $powChallengeService = null,
        private bool $enforcePow = false,
    ) {
        parent::__construct($responseFactory);
    }

    public function subscribe(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validateDto($request, CmsNewsletterSubscribeDto::class);
        $engineCheck = $validation->dto instanceof CmsNewsletterSubscribeDto
            ? $validation->dto->validateViaFieldEngine()
            : null;
        if (
            !$validation->isValid
            || !$validation->dto instanceof CmsNewsletterSubscribeDto
            || ($engineCheck !== null && !$engineCheck->isValid)
        ) {
            $fallbackErrors = $engineCheck !== null ? $engineCheck->errors : [];

            return $this->jsonError(
                $this->responseFactory,
                'Invalid newsletter subscription payload.',
                422,
                $validation->errors !== [] ? $validation->errors : $fallbackErrors
            );
        }
        if (!$this->verifyOptionalPow($validation->dto->powPayload)) {
            return $this->jsonError($this->responseFactory, 'Proof-of-Work challenge verification failed.', 422);
        }

        $result = $this->newsletterService->requestSubscription(
            $validation->dto,
            $this->resolveLocale($request, $validation->dto->languageCode),
            $this->resolveClientIp($request),
            $request->getUri()->getHost(),
            null,
            trim($request->getHeaderLine('User-Agent')) ?: null
        );

        return $this->jsonSuccess($this->responseFactory, $result);
    }

    public function confirm(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validateDto($request, CmsNewsletterTokenActionDto::class);
        if (!$validation->isValid || !$validation->dto instanceof CmsNewsletterTokenActionDto) {
            return $this->jsonError(
                $this->responseFactory,
                'Invalid confirmation token payload.',
                422,
                $validation->errors
            );
        }

        $result = $this->newsletterService->confirmDoiToken(
            $validation->dto->token,
            $this->resolveClientIp($request),
            null,
            trim($request->getHeaderLine('User-Agent')) ?: null
        );
        if (!$result['confirmed']) {
            return $this->jsonError($this->responseFactory, 'Confirmation token is invalid or expired.', 410);
        }

        return $this->jsonSuccess($this->responseFactory, $result);
    }

    public function unsubscribe(ServerRequestInterface $request): ResponseInterface
    {
        $tokenProbe = $this->validateDto($request, CmsNewsletterTokenActionDto::class);
        if ($tokenProbe->dto instanceof CmsNewsletterTokenActionDto && trim($tokenProbe->dto->token) !== '') {
            return $this->confirmTokenUnsubscribe($request);
        }

        $validation = $this->validateDto($request, CmsNewsletterUnsubscribeRequestDto::class);
        if (!$validation->isValid || !$validation->dto instanceof CmsNewsletterUnsubscribeRequestDto) {
            return $this->jsonError(
                $this->responseFactory,
                'Invalid unsubscribe request payload.',
                422,
                $validation->errors
            );
        }
        return $this->verifyOptionalPow($validation->dto->powPayload)
            ? $this->dispatchUnsubscribeLinkRequest($request, $validation->dto)
            : $this->jsonError($this->responseFactory, 'Proof-of-Work challenge verification failed.', 422);
    }

    private function dispatchUnsubscribeLinkRequest(
        ServerRequestInterface $request,
        CmsNewsletterUnsubscribeRequestDto $dto
    ): ResponseInterface {
        $result = $this->unsubscribeService->requestUnsubscribeLink(
            $dto,
            $this->resolveLocale($request),
            $this->resolveClientIp($request),
            $request->getUri()->getHost()
        );

        return $this->jsonSuccess($this->responseFactory, $result);
    }

    private function confirmTokenUnsubscribe(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validateDto($request, CmsNewsletterTokenActionDto::class);
        if (!$validation->isValid || !$validation->dto instanceof CmsNewsletterTokenActionDto) {
            return $this->jsonError($this->responseFactory, 'Invalid unsubscribe token.', 422, $validation->errors);
        }

        $result = $this->unsubscribeService->confirmUnsubscribeToken(
            $validation->dto,
            $this->resolveClientIp($request),
            trim($request->getHeaderLine('User-Agent')) ?: null
        );
        if (!$result['updated']) {
            return $this->jsonError($this->responseFactory, 'Unsubscribe token is invalid or expired.', 410);
        }

        return $this->jsonSuccess($this->responseFactory, $result);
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

    private function verifyOptionalPow(string $powPayload): bool
    {
        if ($this->powChallengeService === null) {
            return true;
        }

        return $powPayload === '' ? !$this->enforcePow : $this->powChallengeService->verifySolution($powPayload);
    }
}
