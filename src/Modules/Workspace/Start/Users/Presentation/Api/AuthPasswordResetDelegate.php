<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Modules\Workspace\Start\Users\Application\DTO\PasswordResetConfirmRequestDto;
use App\Modules\Workspace\Start\Users\Application\DTO\PasswordResetInitiateRequestDto;
use App\Modules\Workspace\Start\Users\Application\Service\PasswordResetService;
use App\Modules\Workspace\Start\Users\Application\Service\PasswordResetServiceInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Delegate handling password reset API operations.
 *
 * Enforces centralized validation and zero controller stream parsing.
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Api
 */
final readonly class AuthPasswordResetDelegate
{
    use ApiResponseTrait;

    private RequestValidationService $validationService;
    private TrustedDomainService $trustedDomainService;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private AuthUserContextResolver $userContextResolver,
        ?RequestValidationService $validationService = null,
        ?TrustedDomainService $trustedDomainService = null
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->trustedDomainService = $trustedDomainService ?? new TrustedDomainService();
    }

    public function forgotPassword(
        ServerRequestInterface $request,
        ?PasswordResetServiceInterface $service
    ): ResponseInterface {
        if ($service === null) {
            return $this->jsonError($this->responseFactory, 'Password reset service is unavailable.', 500);
        }

        $validation = $this->validationService->validateRequest($request, PasswordResetInitiateRequestDto::class);
        if (!$validation->isValid()) {
            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => false,
                'success' => false,
                'message' => 'Validation failed for password reset request.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        /** @var PasswordResetInitiateRequestDto $dto */
        $dto = $validation->getDto();

        return $this->dispatchPasswordReset($request, $service, $dto);
    }

    private function dispatchPasswordReset(
        ServerRequestInterface $request,
        PasswordResetServiceInterface $service,
        PasswordResetInitiateRequestDto $dto
    ): ResponseInterface {
        $ip = $this->userContextResolver->resolveClientIp($request);
        $ua = (string) ($request->getHeaderLine('User-Agent') ?: 'API-Client');
        $baseUrl = $this->resolveBaseUrl($request);
        if ($baseUrl === '') {
            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => true,
                'success' => true,
                'message' => PasswordResetService::GENERIC_SUCCESS_MESSAGE,
            ]);
        }

        $queryParams = $request->getQueryParams();
        $acceptHeader = strtolower($request->getHeaderLine('Accept-Language'));
        $locale = $dto->locale !== '' ? $dto->locale : (string) ($queryParams['locale'] ?? '');
        if ($locale === '') {
            $locale = str_starts_with($acceptHeader, 'en') ? 'en' : 'pl';
        }

        $result = $service->requestPasswordReset($dto->login, $ip, $ua, $baseUrl, $locale);
        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'success' => true,
            'message' => $result['message'],
        ]);
    }

    public function resetPassword(
        ServerRequestInterface $request,
        ?PasswordResetServiceInterface $service
    ): ResponseInterface {
        if ($service === null) {
            return $this->jsonError($this->responseFactory, 'Password reset service is unavailable.', 500);
        }

        $validation = $this->validationService->validateRequest($request, PasswordResetConfirmRequestDto::class);
        if (!$validation->isValid()) {
            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => false,
                'success' => false,
                'message' => 'Validation failed for password reset confirmation.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        /** @var PasswordResetConfirmRequestDto $dto */
        $dto = $validation->getDto();

        $ip = $this->userContextResolver->resolveClientIp($request);
        $ua = (string) ($request->getHeaderLine('User-Agent') ?: 'API-Client');
        $result = $service->completePasswordReset($dto->token, $dto->newPassword, $ip, $ua);

        return ($result['success'] ?? false)
            ? $this->buildJsonResponse($this->responseFactory, [
                'status'  => true,
                'success' => true,
                'message' => $result['message'],
            ])
            : $this->jsonError($this->responseFactory, (string) ($result['message'] ?? 'Reset failed'), 400);
    }

    private function resolveBaseUrl(ServerRequestInterface $request): string
    {
        $tier = $this->userContextResolver->resolveTier($request);
        $resolved = AppUrlResolver::resolveTierUrl(
            $tier,
            $request,
            requireAbsolute: true,
            requireExplicitWildcard: true,
            trustedDomainService: $this->trustedDomainService
        );
        if ($resolved === null || $resolved === '') {
            error_log('[AuthPasswordResetDelegate] Password reset link generation failed closed.');
            return '';
        }
        $clean = rtrim($resolved, '/');
        $suffix = '/' . strtolower($tier->folderName());

        return str_ends_with(strtolower($clean), $suffix)
            ? substr($clean, 0, -strlen($suffix))
            : $clean;
    }
}
