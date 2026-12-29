<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Modules\Workspace\Desk\Emails\Application\DTO\WebmailPasswordChangeRequestDto;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordChangeService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailMfaAccessGuard;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\User\CurrentUser;

/**
 * Dedicated REST API Delegate for Webmail Mailbox Re-Authentication and Queued Server Password Changes.
 */
final readonly class WebmailPasswordApiController
{
    use ApiResponseTrait;

    private RequestValidationService $validator;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CurrentUser $currentUser,
        private WebmailAuthService $authService,
        private ?WebmailPasswordChangeService $passwordService = null,
        private ?WebmailMfaAccessGuard $mfaAccessGuard = null,
        ?RequestValidationService $validator = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    /**
     * POST /api/v1/mail/webmail/mailboxes/{id}/reauth
     */
    public function reauth(
        ServerRequestInterface $request,
        int $id,
        ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $validated = $this->validator->validateRequest($request, WebmailPasswordChangeRequestDto::class);
        if (!$validated->isValid() || !$validated->dto instanceof WebmailPasswordChangeRequestDto) {
            return $this->jsonValidation($this->responseFactory, $validated->getErrors());
        }

        $dto = $validated->dto;
        if ($dto->resolvedNewPassword() === '') {
            return $this->jsonValidation($this->responseFactory, ['password' => ['New password is required.']]);
        }

        $reauthDto = new WebmailPasswordChangeRequestDto(
            mode: WebmailPasswordChangeRequestDto::MODE_LOCAL_REAUTH,
            mailboxId: $id,
            newPassword: $dto->resolvedNewPassword(),
            rememberCredentials: $dto->rememberCredentials,
        );

        return $this->executeDto($request, $id, $reauthDto, $ctx);
    }

    /**
     * POST /api/v1/mail/webmail/mailboxes/{id}/password
     */
    public function changePassword(
        ServerRequestInterface $request,
        int $id,
        ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $validated = $this->validator->validateRequest($request, WebmailPasswordChangeRequestDto::class);
        if (!$validated->isValid() || !$validated->dto instanceof WebmailPasswordChangeRequestDto) {
            return $this->jsonValidation($this->responseFactory, $validated->getErrors());
        }

        return $this->executeDto($request, $id, $validated->dto, $ctx);
    }

    private function executeDto(
        ServerRequestInterface $request,
        int $mailboxId,
        WebmailPasswordChangeRequestDto $dto,
        ?PermissionContext $ctx,
    ): ResponseInterface {
        $userId = (int) ($this->currentUser->getId() ?? 0);
        try {
            $mailbox = $this->resolveOptionalMailbox($mailboxId, $userId);
            $this->mfaAccessGuard?->assertSensitiveMutationAllowed($userId, $mailbox, $ctx);

            return $this->runPasswordServiceOrReauth($mailboxId, $userId, $dto);
        } catch (Exception $e) {
            return $this->mapExceptionToResponse($e, $request);
        }
    }

    private function runPasswordServiceOrReauth(
        int $mailboxId,
        int $userId,
        WebmailPasswordChangeRequestDto $dto,
    ): ResponseInterface {
        if ($this->passwordService !== null) {
            return $this->jsonSuccess(
                $this->responseFactory,
                $this->passwordService->execute($mailboxId, $userId, $dto)
            );
        }
        if ($dto->mode !== WebmailPasswordChangeRequestDto::MODE_LOCAL_REAUTH) {
            return $this->jsonError($this->responseFactory, 'Password queue service is not configured.', 503);
        }

        $this->authService->reauthenticateMailbox(
            $mailboxId,
            $userId,
            $dto->resolvedNewPassword(),
            $dto->rememberCredentials
        );

        return $this->jsonSuccess($this->responseFactory, [
            'status'  => 'updated_immediately',
            'message' => 'Credentials updated successfully.',
        ]);
    }

    private function mapExceptionToResponse(Exception $e, ServerRequestInterface $request): ResponseInterface
    {
        if (!($e instanceof MfaStepUpRequiredException) && !($e instanceof InvalidArgumentException)) {
            error_log('[WebmailPasswordApiController] error: ' . $e->getMessage());
        }

        return match (true) {
            $e instanceof MfaStepUpRequiredException
                => MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request),
            $e instanceof WebmailAuthException
                => $this->jsonError($this->responseFactory, $e->getMessage(), 403),
            $e instanceof InvalidArgumentException
                => $this->jsonValidation($this->responseFactory, ['password' => [$e->getMessage()]]),
            default => $this->jsonError($this->responseFactory, 'Failed to update mailbox credentials.', 400),
        };
    }

    private function resolveOptionalMailbox(int $mailboxId, int $userId): ?UserMailbox
    {
        if ($mailboxId <= 0 || $userId <= 0) {
            return null;
        }
        try {
            return $this->authService->getMailboxForUser($mailboxId, $userId);
        } catch (WebmailException | Exception $e) {
            error_log('[WebmailPasswordApiController] mailbox lookup skipped: ' . $e->getMessage());

            return null;
        }
    }
}
