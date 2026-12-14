<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Mail\Application\Contract\MailSenderServiceInterface;
use App\Modules\Mail\Domain\Model\UserMailbox;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for Outgoing Mail and SMTP Infrastructure.
 *
 * @package App\Modules\Mail\Presentation\Api
 */
final readonly class MailApiController
{
    use ApiResponseTrait;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private MailRepositoryInterface $repository,
        private MailSenderServiceInterface $sender,
        private ?PermissionGuard $permissionGuard = null,
        private ?\App\Modules\Integrations\Application\Service\CertPlOfflineImportService $certPlImport = null,
    ) {
    }

    /** Handles POST /api/v1/security/threat-feeds/cert-pl/import (Panel Control Plane). */
    public function importCertPlFeed(
        ServerRequestInterface $request,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        [$effectiveCtx, $denied] = $this->authorizeMail($ctx, 'integrations', 'edit', $request);
        if ($denied !== null || $effectiveCtx === null) {
            [$effectiveCtx, $denied] = $this->authorizeMail($ctx, 'mail_reputation', 'edit', $request);
        }
        if ($denied !== null || $effectiveCtx === null || $effectiveCtx->actorTierId !== 1) {
            return $this->jsonError(
                $this->responseFactory,
                'Access denied: Panel integrations permission required.',
                403
            );
        }

        $validated = (new \App\Shared\Infrastructure\Validation\RequestValidationService())->validateRequest(
            $request,
            \App\Modules\Integrations\Application\DTO\CertPlOfflineImportDto::class
        );
        $dto = $validated->dto;
        if (!$validated->isValid || !$dto instanceof \App\Modules\Integrations\Application\DTO\CertPlOfflineImportDto) {
            return $this->jsonValidation($this->responseFactory, $validated->errors);
        }

        try {
            $svc = $this->certPlImport
                ?? new \App\Modules\Integrations\Application\Service\CertPlOfflineImportService();
            $response = $this->jsonSuccess(
                $this->responseFactory,
                $svc->importFeed($dto->payload, $request->getUploadedFiles())
            );
        } catch (\InvalidArgumentException $e) {
            $response = $this->jsonValidation($this->responseFactory, ['payload' => [$e->getMessage()]]);
        } catch (Exception $e) {
            error_log('[MailApiController] importCertPlFeed failed: ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, 'Failed to import threat feed.', 500);
        }

        return $response;
    }

    /** Handles POST /api/v1/mail/smtp/{id}/test-connection */
    public function testSmtpConnection(
        ServerRequestInterface $request,
        int $smtpId,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        [, $denied] = $this->authorizeMail($ctx, 'mail_smtp', 'edit', $request);
        if ($denied !== null) {
            return $denied;
        }

        $smtp = $this->repository->findSmtpById($smtpId);
        if ($smtp === null) {
            return $this->jsonError(
                $this->responseFactory,
                sprintf('SMTP configuration with ID %d not found.', $smtpId),
                404
            );
        }

        $payload = (new RequestValidationService())->extractSanitizedBody($request);
        $testRecipient = (string) ($payload['recipient_email'] ?? $smtp->fromEmail);

        return $this->executeSmtpConnectionTest($smtp, $smtpId, $testRecipient);
    }

    private function executeSmtpConnectionTest(
        \App\Modules\Mail\Domain\Model\MailSmtp $smtp,
        int $smtpId,
        string $testRecipient
    ): ResponseInterface {
        if (filter_var($testRecipient, FILTER_VALIDATE_EMAIL) === false) {
            return $this->jsonValidation($this->responseFactory, [
                'recipient_email' => ['A valid test recipient email address is required.'],
            ]);
        }

        $result = $this->sender->testConnection($smtp, $testRecipient);

        return $result['success']
            ? $this->jsonSuccess($this->responseFactory, [
                'smtp_id'   => $smtpId,
                'recipient' => $testRecipient,
                'message'   => $result['message'],
            ])
            : $this->jsonError($this->responseFactory, $result['message'], 502);
    }

    /** Handles POST /api/v1/mail/servers/{id}/test-connection */
    public function testServerConnection(int $serverId, ?PermissionContext $ctx = null): ResponseInterface
    {
        [, $denied] = $this->authorizeMail($ctx, 'mail_servers', 'edit');
        if ($denied !== null) {
            return $denied;
        }

        $server = $this->repository->findMailServerById($serverId);
        if ($server === null) {
            return $this->jsonError(
                $this->responseFactory,
                sprintf('Mail server with ID %d not found.', $serverId),
                404
            );
        }

        $result = $this->sender->testMailServerConnection($server);
        return $result['success']
            ? $this->jsonSuccess($this->responseFactory, [
                'server_id' => $serverId,
                'message'   => $result['message'],
            ])
            : $this->jsonError($this->responseFactory, $result['message'], 502);
    }

    /** Handles POST /api/v1/mail/mailboxes/{id}/test-connection */
    public function testMailboxConnection(
        int $mailboxId,
        ?PermissionContext $ctx = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        [$effectiveCtx, $denied] = $this->authorizeMail($ctx, 'user_mailboxes', 'edit', $request);
        if ($denied !== null || $effectiveCtx === null) {
            return $denied ?? $this->jsonError($this->responseFactory, 'Access denied to mail endpoint.', 403);
        }

        $mailboxOrResponse = $this->resolveAuthorizedMailbox($mailboxId, $effectiveCtx);
        if ($mailboxOrResponse instanceof ResponseInterface) {
            return $mailboxOrResponse;
        }

        return $this->executeMailboxServerTest($mailboxId, $mailboxOrResponse);
    }

    private function resolveAuthorizedMailbox(
        int $mailboxId,
        PermissionContext $effectiveCtx
    ): UserMailbox|ResponseInterface {
        $mailbox = $this->repository->findUserMailboxById($mailboxId);
        if ($mailbox === null) {
            return $this->jsonError(
                $this->responseFactory,
                sprintf('User mailbox with ID %d not found.', $mailboxId),
                404
            );
        }

        return $this->canAccessMailbox($effectiveCtx, $mailbox)
            ? $mailbox
            : $this->jsonError($this->responseFactory, 'Access denied to mailbox.', 403);
    }

    private function executeMailboxServerTest(int $mailboxId, UserMailbox $mailbox): ResponseInterface
    {
        $server = $this->repository->findMailServerById($mailbox->mailServerId);
        if ($server === null) {
            return $this->jsonError(
                $this->responseFactory,
                sprintf('Associated mail server with ID %d not found.', $mailbox->mailServerId),
                404
            );
        }

        $result = $this->sender->testMailboxConnection($mailbox, $server);

        return $result['success']
            ? $this->jsonSuccess($this->responseFactory, [
                'mailbox_id' => $mailboxId,
                'message'    => $result['message'],
            ])
            : $this->jsonError($this->responseFactory, $result['message'], 502);
    }

    /** Handles POST /api/v1/mail/enqueue */
    public function enqueue(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        [, $denied] = $this->authorizeMail($ctx, 'mail_queue', 'create', $request);
        if ($denied !== null) {
            return $denied;
        }

        $payload = (new RequestValidationService())->extractSanitizedBody($request);
        $templateCode = (string) ($payload['template_code'] ?? '');
        $recipientEmail = (string) ($payload['recipient_email'] ?? '');
        $validationErrors = $this->validateEnqueuePayload($templateCode, $recipientEmail);

        if ($validationErrors !== []) {
            return $this->jsonValidation($this->responseFactory, $validationErrors);
        }

        return $this->dispatchEnqueue($payload, $templateCode, $recipientEmail);
    }

    /** @param array<string, mixed> $payload */
    private function dispatchEnqueue(array $payload, string $templateCode, string $recipientEmail): ResponseInterface
    {
        $recipientName = isset($payload['recipient_name']) ? (string) $payload['recipient_name'] : null;
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        $priority = (string) ($payload['priority'] ?? 'normal');
        $lang = (string) ($payload['language_code'] ?? 'en');

        try {
            /** @var array<string, scalar> $typedParams */
            $typedParams = array_filter($params, static fn($v): bool => is_scalar($v));

            $queueId = $this->sender->enqueueFromTemplate(
                templateCode: $templateCode,
                recipientEmail: $recipientEmail,
                recipientName: $recipientName,
                params: $typedParams,
                priority: $priority,
                languageCode: $lang
            );

            return $this->jsonSuccess($this->responseFactory, [
                'queue_id' => $queueId,
                'status'   => 'enqueued',
            ], 201);
        } catch (Exception $e) {
            error_log('[MailApiController] enqueue failed: ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Failed to enqueue outgoing email.', 500);
        }
    }

    /**
     * @return array{0: ?PermissionContext, 1: ?ResponseInterface}
     */
    private function authorizeMail(
        ?PermissionContext $ctx,
        string $module,
        string $action,
        ?ServerRequestInterface $request = null
    ): array {
        $reqCtx = $request?->getAttribute('permission_context');
        $effective = $ctx ?? ($reqCtx instanceof PermissionContext ? $reqCtx : null);
        $guard = $this->permissionGuard;
        $allowed = $guard !== null
            && $effective !== null
            && $effective->isAuthenticated()
            && (
                $guard->canAction($effective, $action, $module)
                || $guard->canTool($effective, 'system_settings')
            );

        return $allowed
            ? [$effective, null]
            : [$effective, $this->jsonError($this->responseFactory, 'Access denied to mail endpoint.', 403)];
    }

    private function canAccessMailbox(PermissionContext $ctx, UserMailbox $mailbox): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }
        if ($mailbox->owner === $ctx->actorUserId || $this->permissionGuard->canTool($ctx, 'system_settings')) {
            return true;
        }

        return $this->permissionGuard->canRecord($ctx, [
            'module' => 'user_mailboxes',
            'id'     => $mailbox->id,
            'owner'  => $mailbox->owner,
        ], 'edit');
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateEnqueuePayload(string $templateCode, string $recipientEmail): array
    {
        $errors = [];
        if ($templateCode === '') {
            $errors['template_code'] = ['Template code is required.'];
        }
        if ($recipientEmail === '') {
            $errors['recipient_email'] = ['Recipient email is required.'];
        } elseif (filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
            $errors['recipient_email'] = ['A valid recipient email address is required.'];
        }
        return $errors;
    }
}
