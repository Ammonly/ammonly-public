<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\SecurityAuditLoggerInterface;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Application\DTO\ImpersonationSwitchRequestDto;
use App\Modules\User\Application\Service\ImpersonationPanelService;
use App\Modules\User\Application\Service\ImpersonationSessionManager;
use App\Modules\User\Application\Service\UserImpersonationService;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Controller for user impersonation, tier-scoped identity switching, and grant configuration.
 *
 * @package App\Modules\User\Presentation\Web
 */
final readonly class ImpersonationWebController
{
    private const string CONTENT_TYPE_PLAIN = 'text/plain; charset=utf-8';
    private const string ROUTE_DASHBOARD = '/dashboard';

    private ImpersonationSessionManager $sessionManager;
    private ImpersonationPanelService $panelService;
    private RequestValidationService $validationService;

    public function __construct(
        private UserImpersonationService         $impersonationService,
        private UserRepositoryInterface          $userRepository,
        private SessionInterface                 $session,
        private CurrentUser                      $currentUser,
        private ResponseFactoryInterface         $responseFactory,
        private ?TwigEnvironment                 $twig = null,
        private ?UserRepositoryInterface         $userUserRepository = null,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        string                                   $appProfile = 'panel',
        ?SecurityAuditLoggerInterface            $securityAuditLogger = null,
        ?ImpersonationSessionManager             $sessionManager = null,
        ?ImpersonationPanelService               $panelService = null,
        ?PermissionGuard                         $permissionGuard = null,
        ?RequestValidationService                $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->sessionManager = $sessionManager ?? new ImpersonationSessionManager(
            $this->session,
            $this->currentUser,
            $impersonationService,
            $responseFactory,
            $instanceContextManager,
            $securityAuditLogger
        );
        $this->panelService = $panelService ?? new ImpersonationPanelService(
            $impersonationService,
            $responseFactory,
            $instanceContextManager,
            $appProfile,
            $permissionGuard,
            $this->validationService
        );
    }

    /**
     * Switches the active session to the target user identity within the actor's tier boundary.
     */
    public function impersonate(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $error = $this->validateImpersonateInput($request, $id, $dto);
        $currentUserSession = $error === null ? $this->sessionManager->resolveCurrentSessionUser() : null;
        $targetContext = $error === null ? $this->resolveTargetContext($request, $dto) : '';
        if ($error === null) {
            $error = $this->sessionManager->validateImpersonationPreconditions(
                $currentUserSession,
                $id,
                $targetContext,
                $request
            );
        }
        if ($error !== null) {
            return $error;
        }

        $targetTier = $this->resolveTargetTier($targetContext);
        $userRepo = $targetTier !== null ? $this->resolveRepositoryForTier($targetTier) : null;
        $targetUser = $userRepo?->findById($id);
        if (
            $targetUser === null
            || !$targetUser->isActive()
            || strtolower($targetUser->getUsername()) === 'system'
        ) {
            return $this->createPlainResponse(404, 'Target user not found or inactive.');
        }

        $this->sessionManager->switchSessionIdentity($currentUserSession, $targetUser, $targetContext, $request);

        return $this->createRedirect(self::ROUTE_DASHBOARD);
    }

    private function validateImpersonateInput(
        ServerRequestInterface $request,
        int $id,
        ?ImpersonationSwitchRequestDto &$dto
    ): ?ResponseInterface {
        $dto = null;
        if ($id <= 0) {
            return $this->createPlainResponse(422, 'Valid positive target user ID is required.');
        }
        $validation = $this->validationService->validateRequest($request, ImpersonationSwitchRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof ImpersonationSwitchRequestDto) {
            return $this->createPlainResponse(422, $validation->getFirstError() ?? 'Invalid impersonation payload.');
        }
        $dto = $validation->dto;

        return null;
    }

    private function resolveTargetContext(
        ServerRequestInterface $request,
        ?ImpersonationSwitchRequestDto $dto
    ): string {
        $params = $request->getQueryParams();
        $targetContext = ($dto !== null && $dto->context !== '')
            ? $dto->context
            : (string) ($params['context'] ?? '');
        if ($targetContext !== '') {
            return $targetContext;
        }

        return ($this->instanceContextManager !== null && $this->instanceContextManager->isRemote())
            ? 'crm'
            : 'panel';
    }

    /**
     * Reverts active impersonation session back to the primary impersonator identity.
     */
    public function revert(ServerRequestInterface $request): ResponseInterface
    {
        $this->sessionManager->revertSession($request);

        return $this->createRedirect(self::ROUTE_DASHBOARD);
    }

    /**
     * Renders dedicated impersonation grants configuration panel.
     */
    public function panel(ServerRequestInterface $request): ResponseInterface
    {
        $currentUserSession = $this->sessionManager->resolveCurrentSessionUser();
        $accessError = $this->panelService->checkAdminAccess($currentUserSession, true);
        if ($accessError !== null) {
            return $accessError;
        }

        $viewModel = $this->panelService->buildPanelViewModel($request);
        $html = $this->twig?->render('@User/impersonation_config.twig', $viewModel)
            ?? 'Template renderer unavailable.';

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Searches active users for AJAX autocomplete in impersonation management.
     */
    public function searchUsers(ServerRequestInterface $request): ResponseInterface
    {
        $currentUserSession = $this->sessionManager->resolveCurrentSessionUser();
        $accessError = $this->panelService->checkAdminAccess($currentUserSession, false);
        if ($accessError !== null) {
            return $accessError;
        }

        $users = $this->panelService->searchUsers($request);
        $response = $this->responseFactory->createResponse(200);
        $payload = json_encode(['success' => true, 'users' => $users], JSON_THROW_ON_ERROR);
        $response->getBody()->write($payload);

        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /**
     * Saves updated impersonation grants for a specific user in the active context.
     */
    public function saveGrants(ServerRequestInterface $request): ResponseInterface
    {
        $currentUserSession = $this->sessionManager->resolveCurrentSessionUser();
        $accessError = $this->panelService->checkAdminAccess($currentUserSession, true);
        if ($accessError !== null) {
            return $accessError;
        }

        try {
            $redirectUrl = $this->panelService->saveGrantsAndGetRedirect($request, $currentUserSession);
        } catch (InvalidArgumentException $e) {
            return $this->createPlainResponse(422, $e->getMessage());
        }

        return $this->createRedirect($redirectUrl);
    }

    private function resolveTargetTier(string $targetContext): ?AppTier
    {
        $clean = strtolower(trim($targetContext));
        if ($clean === '' || $clean === 'local') {
            return AppTier::Panel;
        }

        return AppTier::tryFromProfile($clean);
    }

    private function resolveRepositoryForTier(AppTier $tier): ?UserRepositoryInterface
    {
        return match ($tier) {
            AppTier::Panel => $this->userRepository,
            AppTier::Crm   => $this->userUserRepository
                ?? $this->impersonationService->resolveUserRepositoryForTier(AppTier::Crm),
            AppTier::Helpdesk, AppTier::Shop => $this->impersonationService->resolveUserRepositoryForTier($tier),
        };
    }

    private function createPlainResponse(int $status, string $message): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($message);

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_PLAIN);
    }

    private function createRedirect(string $url): ResponseInterface
    {
        return $this->responseFactory->createResponse(302)->withHeader('Location', $url);
    }
}
