<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Translation\Domain\Contract\LocaleContextInterface;
use App\Core\Translation\Middleware\LocaleDetectionMiddleware;
use App\Modules\Workspace\Start\Users\Application\DTO\SetLocaleDto;
use App\Modules\Workspace\Start\Users\Application\Service\UserIdentityAccountService;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Translator\TranslatorInterface;
use Yiisoft\User\CurrentUser;

/**
 * REST API Controller for User Language Preferences.
 *
 * Handles switching active locale for the session and saving to user account profile.
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Api
 */
final readonly class LocaleApiController
{
    use ApiResponseTrait;

    private UserIdentityAccountService $accountService;
    private RequestValidationService $validationService;

    public function __construct(
        private LocaleContextInterface $localeContext,
        private TranslatorInterface $translator,
        private SessionInterface $session,
        private CurrentUser $currentUser,
        object $userSource,
        private Psr17Factory $psr17Factory,
        ?RequestValidationService $validationService = null,
    ) {
        $this->accountService = UserIdentityAccountService::fromSource($userSource);
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Sets the active locale for the user session and database record.
     *
     * @param ServerRequestInterface $request HTTP server request.
     * @return ResponseInterface JSON API response.
     */
    public function setLocale(ServerRequestInterface $request): ResponseInterface
    {
        $responder = new ApiJsonResponder($this->psr17Factory);
        $valResult = $this->validationService->validateRequest($request, SetLocaleDto::class);
        if (!$valResult->isValid) {
            return $responder->error(
                $valResult->getFirstError() ?? 'Invalid or unsupported language locale.',
                400,
                null,
                'INVALID_LOCALE',
                $request
            );
        }

        /** @var SetLocaleDto $dto */
        $dto = $valResult->dto;
        $locale = strtolower(trim($dto->locale));

        if (!$this->localeContext->isValidLocale($locale)) {
            return $responder->error(
                'Invalid or unsupported language locale.',
                400,
                null,
                'INVALID_LOCALE',
                $request
            );
        }

        $this->localeContext->setLocale($locale);
        $this->translator->setLocale($locale);

        if ($this->session->isActive()) {
            $this->session->set(LocaleDetectionMiddleware::SESSION_KEY, $locale);
        }

        if (!$this->currentUser->isGuest()) {
            $identity = $this->currentUser->getIdentity();
            $userId = (int) $identity->getId();
            if ($userId > 0) {
                $this->accountService->updateLocale($userId, $locale);
            }
        }

        $isSecure = \App\Core\Security\Http\ClientIpResolver::isHttps($request);
        $tier = UiPreferencesContract::resolveTier($request, $this->session);

        return $responder->success(['locale' => $locale])->withAddedHeader(
            'Set-Cookie',
            UiPreferencesContract::buildSetCookieHeader(
                UiPreferencesContract::COOKIE_LOCALE,
                $locale,
                $isSecure,
                tier: $tier,
            )
        );
    }
}
