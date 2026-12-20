<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use App\Modules\User\Application\DTO\PasswordResetConfirmRequestDto;
use App\Modules\User\Application\DTO\PasswordResetInitiateRequestDto;
use App\Modules\User\Application\Service\PasswordResetService;
use App\Modules\User\Application\Service\PasswordResetServiceInterface;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Storefront Web controller handling customer `/shop/forgot-password` and `/shop/reset-password` flows.
 *
 * @package App\Modules\Shop\Customer\Presentation\Web
 */
final readonly class ShopCustomerPasswordResetWebController
{
    private const string ROUTE_ACCOUNT = '/shop/account';
    private const string ROUTE_LOGIN_RESET_OK = '/shop/login?notice=password_reset_complete';
    private const string VIEW_FORGOT = 'shop/account/forgot_password.twig';
    private const string VIEW_RESET = 'shop/account/reset_password.twig';

    public function __construct(
        private PasswordResetServiceInterface $passwordResetService,
        private ShopCatalogService $catalogService,
        private ShopCartService $cartService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ShopCustomerSessionManager $sessionManager = new ShopCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private TrustedDomainService $trustedDomainService = new TrustedDomainService(),
        private ?TranslatorInterface $translator = null,
        private ?ShopCustomerAccountService $customerService = null
    ) {
    }

    public function forgotPasswordForm(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->sessionManager->getAuthenticatedCustomerId($request, $this->session) !== null) {
            return $this->redirect(self::ROUTE_ACCOUNT);
        }

        return $this->renderTemplate($request, self::VIEW_FORGOT, ['error_msg' => null, 'info_msg' => null]);
    }

    public function forgotPasswordSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $val = $this->validationService->validateRequest($request, PasswordResetInitiateRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof PasswordResetInitiateRequestDto) {
            return $this->renderTemplate($request, self::VIEW_FORGOT, [
                'error_msg' => $val->getFirstError() ?? 'Invalid email address.',
                'info_msg'  => null,
            ], 400);
        }

        $locale = StorefrontWebContextHelper::resolveShopLocale($request);
        $baseUrl = $this->resolveSafeBaseUrl($request);
        if ($baseUrl !== '') {
            $this->passwordResetService->requestPasswordReset(
                loginOrEmail: $val->dto->login,
                ipAddress: ClientIpResolver::fromEnvironment()->resolve($request),
                userAgent: $request->getHeaderLine('User-Agent'),
                appBaseUrl: $baseUrl,
                requestLocale: $locale
            );
        }

        return $this->renderTemplate($request, self::VIEW_FORGOT, [
            'error_msg' => null,
            'info_msg'  => StorefrontWebContextHelper::translateShopKey(
                $this->translator,
                'auth_forgot_sent_banner',
                $locale,
                PasswordResetService::GENERIC_SUCCESS_MESSAGE
            ),
        ]);
    }

    public function resetPasswordForm(ServerRequestInterface $request): ResponseInterface
    {
        $token = trim((string) ($request->getQueryParams()['token'] ?? ''));
        $validation = $this->passwordResetService->validateToken($token);
        $isValid = (bool) ($validation['valid'] ?? false);

        return $this->renderTemplate($request, self::VIEW_RESET, [
            'token'       => $token,
            'token_valid' => $isValid,
            'error_msg'   => $isValid ? null : (string) ($validation['error'] ?? 'Invalid or expired reset token.'),
        ], $isValid ? 200 : 400);
    }

    public function resetPasswordSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $rawToken = trim((string) ($body['token'] ?? ''));
        $validated = $this->validateConfirmInput($request, $body, $rawToken);
        if ($validated instanceof ResponseInterface) {
            return $validated;
        }

        $preValidation = $this->passwordResetService->validateToken($validated->token);
        $verifiedUserId = ($preValidation['valid'] ?? false) === true ? (int) ($preValidation['user_id'] ?? 0) : 0;
        $result = $this->passwordResetService->completePasswordReset(
            rawToken: $validated->token,
            newPassword: $validated->newPassword,
            ipAddress: ClientIpResolver::fromEnvironment()->resolve($request),
            userAgent: $request->getHeaderLine('User-Agent')
        );
        if ($result['success']) {
            if ($verifiedUserId > 0) {
                $this->customerService?->confirmEmailOwnership($verifiedUserId);
            }
            return $this->redirect(self::ROUTE_LOGIN_RESET_OK);
        }

        $tokenStillValid = (bool) ($this->passwordResetService->validateToken($validated->token)['valid'] ?? false);

        return $this->renderTemplate($request, self::VIEW_RESET, [
            'token'       => $validated->token,
            'token_valid' => $tokenStillValid,
            'error_msg'   => $result['message'],
        ], 400);
    }

    /** @param array<string, mixed> $body */
    private function validateConfirmInput(
        ServerRequestInterface $request,
        array $body,
        string $rawToken
    ): PasswordResetConfirmRequestDto|ResponseInterface {
        $val = $this->validationService->validateRequest($request, PasswordResetConfirmRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof PasswordResetConfirmRequestDto) {
            $tokenValid = (bool) ($this->passwordResetService->validateToken($rawToken)['valid'] ?? false);
            return $this->renderTemplate($request, self::VIEW_RESET, [
                'token'       => $rawToken,
                'token_valid' => $tokenValid,
                'error_msg'   => $val->getFirstError() ?? 'Invalid password reset payload.',
            ], 400);
        }

        $confirm = array_key_exists('confirm_password', $body) ? (string) $body['confirm_password'] : null;
        if ($confirm !== null && !hash_equals($val->dto->newPassword, $confirm)) {
            return $this->renderTemplate($request, self::VIEW_RESET, [
                'token'       => $val->dto->token,
                'token_valid' => true,
                'error_msg'   => 'Passwords do not match.',
            ], 422);
        }

        return $val->dto;
    }

    private function resolveSafeBaseUrl(ServerRequestInterface $request): string
    {
        $resolved = AppUrlResolver::resolveTierUrl(
            AppTier::shop(),
            $request,
            requireAbsolute: true,
            requireExplicitWildcard: true,
            trustedDomainService: $this->trustedDomainService
        );
        if ($resolved === null || $resolved === '') {
            error_log('[ShopCustomerPasswordResetWebController] Password reset link generation failed closed.');
            return '';
        }
        $clean = rtrim($resolved, '/');

        return str_ends_with(strtolower($clean), '/shop') ? substr($clean, 0, -5) : $clean;
    }

    /** @param array<string, mixed> $extra */
    private function renderTemplate(
        ServerRequestInterface $req,
        string $template,
        array $extra,
        int $status = 200
    ): ResponseInterface {
        $base = StorefrontWebContextHelper::buildAuthViewData(
            $req,
            $this->catalogService,
            $this->cartService,
            $this->sessionManager,
            $this->session,
            null,
            self::ROUTE_ACCOUNT
        );
        $html = $this->twig->render($template, array_merge($base, [
            'password_min_length' => \App\Core\Security\Password\PasswordStrengthValidator::MIN_PASSWORD_LENGTH,
        ], $extra));

        return StorefrontWebContextHelper::createHtmlResponse($this->responseFactory, $html, $status);
    }

    private function redirect(string $url): ResponseInterface
    {
        return $this->responseFactory->createResponse(302)->withHeader('Location', $url);
    }
}
