<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Modules\Workspace\Start\Users\Application\DTO\PasswordResetConfirmRequestDto;
use App\Modules\Workspace\Start\Users\Application\DTO\PasswordResetInitiateRequestDto;
use App\Modules\Workspace\Start\Users\Presentation\Api\AuthApiController;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Shared\Utils\JsonArrayHelper;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Browser Web controller for forgot-password and reset-password flows using centralized DTO validation.
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Web
 */
final readonly class PasswordResetWebController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string ROUTE_LOGIN = '/login';
    private const string TEMPLATE_FORGOT = 'auth/forgot_password.twig';
    private const string TEMPLATE_RESET = 'auth/reset_password.twig';

    private RequestValidationService $validationService;

    /**
     * @param Closure(?ServerRequestInterface): array<string, mixed> $uiVarsResolver
     * @param Closure(?ServerRequestInterface): string $basePathResolver
     * @param Closure(?string, ?ServerRequestInterface): ResponseInterface $loginFormRenderer
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private TwigEnvironment $twig,
        private AuthApiController $authApiController,
        private ?SessionInterface $session,
        private Closure $uiVarsResolver,
        private Closure $basePathResolver,
        private Closure $loginFormRenderer,
        ?RequestValidationService $validationService = null
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Renders forgot password request form. */
    public function forgotPasswordForm(?ServerRequestInterface $request = null): ResponseInterface
    {
        $vars = ($this->uiVarsResolver)($request) + ['error' => null, 'success' => null];

        return $this->htmlResponse($this->twig->render(self::TEMPLATE_FORGOT, $vars));
    }

    /** Handles forgot password request form submission with DTO validation. */
    public function forgotPasswordSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validationService->validateRequest($request, PasswordResetInitiateRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof PasswordResetInitiateRequestDto) {
            $vars = ($this->uiVarsResolver)($request) + [
                'error'   => $validation->getFirstError() ?? 'Login or email identifier is required.',
                'success' => null,
            ];

            return $this->htmlResponse($this->twig->render(self::TEMPLATE_FORGOT, $vars), 422);
        }

        $dto = $validation->dto;
        $sessionLocale = ($this->session !== null && $this->session->isActive())
            ? (string) $this->session->get(UiPreferencesContract::SESSION_LOCALE, '')
            : '';
        $effectiveLocale = $dto->locale !== '' ? $dto->locale : $sessionLocale;
        $effectiveRequest = $request->withParsedBody([
            'login'  => $dto->login,
            'locale' => $effectiveLocale,
        ]);

        $apiResponse = $this->authApiController->forgotPassword($effectiveRequest);
        $payload = JsonArrayHelper::decode((string) $apiResponse->getBody());
        $vars = ($this->uiVarsResolver)($request) + [
            'error'   => null,
            'success' => $payload['message'] ?? 'Password reset instructions have been sent.',
        ];

        return $this->htmlResponse($this->twig->render(self::TEMPLATE_FORGOT, $vars));
    }

    /** Renders reset password form for user with valid link token. */
    public function resetPasswordForm(ServerRequestInterface $request): ResponseInterface
    {
        $token = (string) (($request->getQueryParams())['token'] ?? '');
        if ($token === '') {
            return $this->redirect(($this->basePathResolver)($request) . self::ROUTE_LOGIN);
        }
        $vars = ($this->uiVarsResolver)($request) + ['error' => null, 'token' => $token];

        return $this->htmlResponse($this->twig->render(self::TEMPLATE_RESET, $vars));
    }

    /** Handles reset password form submission with DTO validation. */
    public function resetPasswordSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validationService->validateRequest($request, PasswordResetConfirmRequestDto::class);
        $dto = $validation->dto instanceof PasswordResetConfirmRequestDto ? $validation->dto : null;
        $token = $dto !== null ? $dto->token : '';

        if (!$validation->isValid() || $dto === null) {
            $vars = ($this->uiVarsResolver)($request) + [
                'error' => $validation->getFirstError() ?? 'Failed to reset password.',
                'token' => $token,
            ];

            return $this->htmlResponse($this->twig->render(self::TEMPLATE_RESET, $vars), 422);
        }

        $apiResponse = $this->authApiController->resetPassword($request);
        $payload = JsonArrayHelper::decode((string) $apiResponse->getBody());
        if ($apiResponse->getStatusCode() !== 200 || !($payload['status'] ?? false)) {
            $vars = ($this->uiVarsResolver)($request) + [
                'error' => $payload['message'] ?? 'Failed to reset password.',
                'token' => $token,
            ];

            return $this->htmlResponse($this->twig->render(self::TEMPLATE_RESET, $vars), 400);
        }

        $msg = (string) ($payload['message'] ?? 'Password has been changed. You can now log in.');

        return ($this->loginFormRenderer)($msg, $request);
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }

    private function redirect(string $location): ResponseInterface
    {
        return $this->responseFactory->createResponse(302)->withHeader('Location', $location);
    }
}
