<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Translation\Domain\Contract\LocaleContextInterface;
use App\Core\Translation\Middleware\LocaleDetectionMiddleware;
use App\Modules\User\Application\DTO\SetLocaleDto;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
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
 * @package App\Modules\User\Presentation\Api
 */
final readonly class LocaleApiController
{
    use ApiResponseTrait;

    private RequestValidationService $validationService;

    /**
     * LocaleApiController constructor.
     *
     * @param LocaleContextInterface        $localeContext     Locale context manager.
     * @param TranslatorInterface           $translator        Yii3 translator service.
     * @param SessionInterface              $session           Session interface.
     * @param CurrentUser                   $currentUser       Current user identity.
     * @param UserRepositoryInterface       $userRepository    User repository contract.
     * @param Psr17Factory                  $psr17Factory      PSR-17 response factory.
     * @param RequestValidationService|null $validationService Optional request validation service.
     */
    public function __construct(
        private LocaleContextInterface $localeContext,
        private TranslatorInterface $translator,
        private SessionInterface $session,
        private CurrentUser $currentUser,
        private UserRepositoryInterface $userRepository,
        private Psr17Factory $psr17Factory,
        ?RequestValidationService $validationService = null,
    ) {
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
        $valResult = $this->validationService->validateRequest($request, SetLocaleDto::class);
        if (!$valResult->isValid) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => $valResult->getFirstError() ?? 'Invalid or unsupported language locale.',
            ], 400);
        }

        /** @var SetLocaleDto $dto */
        $dto = $valResult->dto;
        $locale = strtolower(trim($dto->locale));

        if (!$this->localeContext->isValidLocale($locale)) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => 'Invalid or unsupported language locale.',
            ], 400);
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
                $this->userRepository->updateLocale($userId, $locale);
            }
        }

        $isSecure = \App\Core\Security\Http\ClientIpResolver::isHttps($request);
        $tier = UiPreferencesContract::resolveTier($request, $this->session);

        return $this->jsonResponse([
            'success' => true,
            'data'    => [
                'locale' => $locale,
            ],
        ])->withAddedHeader(
            'Set-Cookie',
            UiPreferencesContract::buildSetCookieHeader(
                UiPreferencesContract::COOKIE_LOCALE,
                $locale,
                $isSecure,
                tier: $tier,
            )
        );
    }

    /**
     * Builds standard JSON response.
     *
     * @param array<string, mixed> $data       Payload data array.
     * @param int                  $statusCode HTTP status code.
     * @return ResponseInterface Formatted JSON response.
     */
    private function jsonResponse(array $data, int $statusCode = 200): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($statusCode)
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response->getBody()->write($json !== false ? $json : '{}');

        return $response;
    }
}
