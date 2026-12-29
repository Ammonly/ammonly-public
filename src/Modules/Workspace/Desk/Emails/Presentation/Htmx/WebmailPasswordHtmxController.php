<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Http\HtmxTriggerResponder;

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Desk\Emails\Application\DTO\WebmailPasswordChangeRequestDto;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordChangeService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailMfaAccessGuard;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * HTMX Partial Controller for Webmail Password Updates, Queued Server Password Changes, and MFA Mailbox Unlock.
 */
final readonly class WebmailPasswordHtmxController
{
    private const string TEMPLATE_ALERT = 'mail/webmail/partials/alert.twig';
    private const string ALERT_CLASS_SMALL = 'py-2 px-3 small';

    private RequestValidationService $validator;

    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthService $authService,
        private ?WebmailPasswordChangeService $passwordService = null,
        private ?WebmailMfaAccessGuard $mfaAccessGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?RequestValidationService $validator = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    /**
     * Handles POST /htmx/mail/settings/password.
     */
    public function changePassword(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) ($this->currentUser->getId() ?? 0);
        $validated = $this->validator->validateRequest($request, WebmailPasswordChangeRequestDto::class);
        if (!$validated->isValid() || !$validated->dto instanceof WebmailPasswordChangeRequestDto) {
            $firstErr = $validated->getFirstError() ?? 'Invalid password request payload.';

            return $this->renderAlert('danger', $firstErr, 422);
        }

        $dto = $validated->dto;
        if ($dto->mailboxId <= 0) {
            return $this->renderAlert('danger', 'Valid mailbox ID is required.', 422);
        }

        return $this->executePasswordMutation($request, $userId, $dto);
    }

    /**
     * Handles POST /htmx/mail/mfa-unlock to trigger or confirm session MFA unlock for a protected mailbox.
     */
    public function unlockMailbox(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) ($this->currentUser->getId() ?? 0);
        $validated = $this->validator->validateRequest($request, WebmailPasswordChangeRequestDto::class);
        $mailboxId = ($validated->isValid() && $validated->dto instanceof WebmailPasswordChangeRequestDto)
            ? $validated->dto->mailboxId
            : 0;
        if ($mailboxId <= 0) {
            return $this->renderAlert('danger', 'Valid mailbox ID is required.', 422);
        }

        try {
            $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
            $this->mfaAccessGuard?->assertMailboxUnlocked($mailbox, $userId);
            $basePath = $this->resolveBasePath($request);

            return $this->responseFactory->createResponse(200)
                ->withHeader('HX-Redirect', $basePath . '/mail?mailbox_id=' . $mailbox->id);
        } catch (Exception $e) {
            return $this->mapHtmxException($e, $request, 'Unable to unlock mailbox.');
        }
    }

    private function executePasswordMutation(
        ServerRequestInterface $request,
        int $userId,
        WebmailPasswordChangeRequestDto $dto,
    ): ResponseInterface {
        $ctx = $this->resolvePermissionContext($request);
        try {
            $mailbox = $this->resolveMailboxOrNull($dto->mailboxId, $userId);
            $this->mfaAccessGuard?->assertSensitiveMutationAllowed($userId, $mailbox, $ctx);

            return $this->dispatchPasswordServiceAction($userId, $dto);
        } catch (Exception $e) {
            return $this->mapHtmxException($e, $request, null);
        }
    }

    private function dispatchPasswordServiceAction(
        int $userId,
        WebmailPasswordChangeRequestDto $dto,
    ): ResponseInterface {
        if ($this->passwordService === null) {
            if ($dto->mode !== WebmailPasswordChangeRequestDto::MODE_LOCAL_REAUTH) {
                return $this->renderAlert('danger', 'Password queue service is unavailable.', 503);
            }
            $this->authService->reauthenticateMailbox(
                $dto->mailboxId,
                $userId,
                $dto->resolvedNewPassword(),
                $dto->rememberCredentials
            );

            return $this->renderAlert('success', 'Saved mailbox password has been verified and updated.');
        }

        $outcome = $this->passwordService->execute($dto->mailboxId, $userId, $dto);
        $type = $outcome['status'] === 'queued' ? 'info' : 'success';

        return HtmxTriggerResponder::withTriggers(
            $this->renderAlert($type, $outcome['message']),
            ['webmailPasswordTaskQueued' => $outcome['status']]
        );
    }

    private function mapHtmxException(
        Exception $e,
        ServerRequestInterface $request,
        ?string $fallbackMsg,
    ): ResponseInterface {
        if (!($e instanceof MfaStepUpRequiredException) && !($e instanceof InvalidArgumentException)) {
            error_log('[WebmailPasswordHtmxController] action failed: ' . $e->getMessage());
        }

        return match (true) {
            $e instanceof MfaStepUpRequiredException
                => MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request),
            $e instanceof WebmailAuthException
                => $this->renderAlert('danger', $e->getMessage(), 403),
            $e instanceof InvalidArgumentException
                => $this->renderAlert('danger', $e->getMessage(), 422),
            default => $this->renderAlert('danger', $fallbackMsg ?? $e->getMessage(), 400),
        };
    }

    private function resolveMailboxOrNull(int $mailboxId, int $userId): ?UserMailbox
    {
        try {
            return $this->authService->getMailboxForUser($mailboxId, $userId);
        } catch (WebmailException | Exception $e) {
            error_log('[WebmailPasswordHtmxController] mailbox lookup skipped: ' . $e->getMessage());

            return null;
        }
    }

    private function resolvePermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        $attr = $request->getAttribute('permission_context') ?? $request->getAttribute(PermissionContext::class);
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory?->createFromRequest($request);
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $rx = '#^/(' . implode('|', TierRegistry::names()) . ')(?=/|$)#';
        if (preg_match($rx, $request->getUri()->getPath(), $m) === 1) {
            return '/' . $m[1];
        }
        if ((string) getenv('APP_TIER') !== '') {
            return (new TierPrefixResolver())->resolveTier()->baseUri();
        }

        return '';
    }

    private function renderAlert(string $type, string $message, int $status = 200): ResponseInterface
    {
        $html = $this->twig->render(self::TEMPLATE_ALERT, [
            'type'    => $type,
            'message' => $message,
            'class'   => self::ALERT_CLASS_SMALL,
        ]);

        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);

        return $response;
    }
}
