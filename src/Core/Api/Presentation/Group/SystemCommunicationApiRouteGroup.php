<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Presentation\Api\CronApiController;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\MailApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\WebmailApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\WebmailEventsApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Security\WebmailPermissionAuthorizer;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles REST API routing for Webmail, Mail Servers, and Cron task endpoints.
 *
 * Enforces fail-closed CBAC via injected PermissionGuard and strict HTTP verb checks
 * (POST-only mutations on Cron lock/unlock/cleanup/log endpoints).
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class SystemCommunicationApiRouteGroup
{
    private const string ERR_WEBMAIL_FORBIDDEN = 'Access denied to webmail.';
    private const string ERR_ACCOUNT_MANAGE_FORBIDDEN = 'Forbidden: Webmail account management permission required.';

    public function __construct(
        private ?WebmailApiController       $webmailApi = null,
        private ?WebmailEventsApiController $webmailEventsApi = null,
        private ?MailApiController          $mailApi = null,
        private ?CronApiController          $cronApi = null,
        private ?ResponseFactoryInterface   $factory = null,
        private ?PermissionGuard            $permissionGuard = null,
    ) {
    }

    /** Routes mail and cron communication requests. */
    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        $reqWithCtx = $req->withAttribute('permission_context', $ctx);
        if (str_starts_with($path, '/api/v1/cron')) {
            return $this->routeGuardedCron($path, $reqWithCtx, $ctx);
        }
        if ($this->isWebmailEndpointPath($path)) {
            return $this->routeGuardedWebmail($path, $reqWithCtx, $ctx);
        }

        return $this->routeMailServerEndpoints($path, $reqWithCtx, $ctx);
    }

    private function routeGuardedCron(
        string $path,
        ServerRequestInterface $reqWithCtx,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->permissionGuard === null || !$this->permissionGuard->canTool($ctx, 'cron_manager')) {
            return $this->jsonError('Superuser privileges are required for cron tasks.', 403);
        }

        return $this->routeCronTaskEndpoints($path, $reqWithCtx, $ctx);
    }

    private function routeGuardedWebmail(
        string $path,
        ServerRequestInterface $reqWithCtx,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->permissionGuard === null) {
            return $this->jsonError(self::ERR_WEBMAIL_FORBIDDEN, 403);
        }
        $auth = new WebmailPermissionAuthorizer($this->permissionGuard);
        if (!$auth->canAccessWebmail($reqWithCtx, $ctx)) {
            return $this->jsonError(self::ERR_WEBMAIL_FORBIDDEN, 403);
        }

        return $this->routeWebmailAccountEndpoints($path, $reqWithCtx, $ctx, $auth)
            ?? $this->routeWebmailMailboxEndpoints($path, $reqWithCtx, $ctx, $auth);
    }

    private function isWebmailEndpointPath(string $path): bool
    {
        return str_starts_with($path, '/api/v1/mail/webmail/')
            || in_array($path, [
                '/api/v1/mail/events',
                '/api/v1/mail/sync',
                '/api/v1/mail/accounts',
                '/api/v1/mail/send',
            ], true);
    }

    private function routeWebmailAccountEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
        WebmailPermissionAuthorizer $auth,
    ): ?ResponseInterface {
        return match (true) {
            $path === '/api/v1/mail/events' && $req->getMethod() === 'GET'
                => $this->webmailEventsApi?->stream($req, $ctx),
            $path === '/api/v1/mail/webmail/recipients' && $req->getMethod() === 'GET'
                => $this->webmailApi?->recipients($req),
            $path === '/api/v1/mail/webmail/organization-domains' && $req->getMethod() === 'GET'
                => $this->webmailApi?->organizationDomains($req, $ctx),
            ($path === '/api/v1/mail/webmail/check-new' || $path === '/api/v1/mail/sync')
                && in_array($req->getMethod(), ['GET', 'POST'], true)
                => $this->webmailApi?->checkNew($req),
            ($path === '/api/v1/mail/webmail/accounts' || $path === '/api/v1/mail/accounts')
                && $req->getMethod() === 'GET'
                => $this->webmailApi?->accounts($req, $ctx),
            $path === '/api/v1/mail/webmail/connect' && $req->getMethod() === 'POST'
                => $auth->canPerformAction($req, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE, 'edit', $ctx)
                    ? $this->webmailApi?->connect($req, $ctx)
                    : $this->jsonError(self::ERR_ACCOUNT_MANAGE_FORBIDDEN, 403),
            default => null,
        };
    }

    private function routeWebmailMailboxEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
        WebmailPermissionAuthorizer $auth,
    ): ?ResponseInterface {
        return $this->routeWebmailMailboxReadEndpoints($path, $req, $ctx, $auth)
            ?? $this->routeWebmailMailboxMutationEndpoints($path, $req, $ctx, $auth);
    }

    private function routeWebmailMailboxReadEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
        WebmailPermissionAuthorizer $auth,
    ): ?ResponseInterface {
        if ($req->getMethod() !== 'GET') {
            return null;
        }
        $canDownload = $auth->canPerformAction(
            $req,
            WebmailPermissionAuthorizer::ACTION_DOWNLOAD_ATTACHMENT,
            'read',
            $ctx
        );

        return match (true) {
            (bool) preg_match('#^/api/v1/mail/webmail/mailboxes/(\d+)/folders$#', $path, $m)
                => $this->webmailApi?->folders((int) $m[1], $req, $ctx),
            (bool) preg_match('#^/api/v1/mail/webmail/mailboxes/(\d+)/messages/([^/]+)/attachments-zip$#', $path, $m)
                => $canDownload
                    ? $this->webmailApi?->downloadAttachmentsZip($req, (int) $m[1], $m[2])
                    : $this->jsonError('Forbidden: Attachment download permission required.', 403),
            (bool) preg_match('#^/api/v1/mail/webmail/mailboxes/(\d+)/messages/([^/]+)/parts/([^/]+)$#', $path, $m)
                => $canDownload
                    ? $this->webmailApi?->downloadAttachment($req, (int) $m[1], $m[2], $m[3], $ctx)
                    : $this->jsonError('Forbidden: Attachment download permission required.', 403),
            (bool) preg_match('#^/api/v1/mail/webmail/mailboxes/(\d+)/messages/([^/]+)$#', $path, $m)
                => $this->webmailApi?->messageDetail($req, (int) $m[1], $m[2]),
            (bool) preg_match('#^/api/v1/mail/webmail/mailboxes/(\d+)/messages$#', $path, $m)
                => $this->webmailApi?->messages($req, (int) $m[1]),
            default => null,
        };
    }

    private function routeWebmailMailboxMutationEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
        WebmailPermissionAuthorizer $auth,
    ): ?ResponseInterface {
        if ($req->getMethod() !== 'POST') {
            return null;
        }
        $response = null;
        $isSendRoute = (bool) preg_match('#^/api/v1/mail/webmail/mailboxes/(\d+)/send$#', $path, $m)
            || $path === '/api/v1/mail/send';
        if ($isSendRoute) {
            $mailboxId = !empty($m[1]) ? (int) $m[1] : 1;
            $response = $auth->canPerformAction($req, WebmailPermissionAuthorizer::ACTION_SEND, 'create', $ctx)
                ? $this->webmailApi?->send($req, $mailboxId)
                : $this->jsonError('Forbidden: Webmail send permission required.', 403);
        } elseif (preg_match('#^/api/v1/mail/webmail/mailboxes/(\d+)/reauth$#', $path, $m) === 1) {
            $response = $auth->canPerformAction($req, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE, 'edit', $ctx)
                ? $this->webmailApi?->reauth($req, (int) $m[1], $ctx)
                : $this->jsonError(self::ERR_ACCOUNT_MANAGE_FORBIDDEN, 403);
        } elseif (preg_match('#^/api/v1/mail/webmail/mailboxes/(\d+)/password$#', $path, $m) === 1) {
            $response = $auth->canPerformAction($req, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE, 'edit', $ctx)
                ? $this->webmailApi?->changePassword($req, (int) $m[1], $ctx)
                : $this->jsonError(self::ERR_ACCOUNT_MANAGE_FORBIDDEN, 403);
        }

        return $response;
    }

    private function routeMailServerEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        return match (true) {
            (bool) preg_match('#^/api/v1/mail/smtp/(\d+)/test-connection$#', $path, $m)
                && $req->getMethod() === 'POST'
                => $this->mailApi?->testSmtpConnection($req, (int) $m[1], $ctx)
                    ?? $this->factory?->createResponse(404),
            (bool) preg_match('#^/api/v1/mail/servers/(\d+)/test-connection$#', $path, $m)
                && $req->getMethod() === 'POST'
                => $this->mailApi?->testServerConnection((int) $m[1], $ctx)
                    ?? $this->factory?->createResponse(404),
            (bool) preg_match('#^/api/v1/mail/mailboxes/(\d+)/test-connection$#', $path, $m)
                && $req->getMethod() === 'POST'
                => $this->mailApi?->testMailboxConnection((int) $m[1], $ctx)
                    ?? $this->factory?->createResponse(404),
            $path === '/api/v1/mail/enqueue' && $req->getMethod() === 'POST'
                => $this->mailApi?->enqueue($req, $ctx) ?? $this->factory?->createResponse(404),
            $path === '/api/v1/security/threat-feeds/cert-pl/import'
                => $req->getMethod() === 'POST'
                    ? ($this->mailApi?->importCertPlFeed($req, $ctx) ?? $this->factory?->createResponse(404))
                    : ($this->factory ?? new Psr17Factory())->createResponse(405),
            default => null,
        };
    }

    private function routeCronTaskEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $method = strtoupper($req->getMethod());
        $factory = $this->factory ?? new Psr17Factory();

        return match (true) {
            $path === '/api/v1/cron/tasks'
                => $method === 'GET'
                    ? ($this->cronApi?->tasks($req, $ctx) ?? $factory->createResponse(404))
                    : $factory->createResponse(405),
            (bool) preg_match('#^/api/v1/cron/lock/(\d+)$#', $path, $m)
                => $method === 'POST'
                    ? ($this->cronApi?->lock((int) $m[1], $req, $ctx) ?? $factory->createResponse(404))
                    : $factory->createResponse(405),
            (bool) preg_match('#^/api/v1/cron/unlock/(\d+)$#', $path, $m)
                => $method === 'POST'
                    ? ($this->cronApi?->unlock($req, (int) $m[1]) ?? $factory->createResponse(404))
                    : $factory->createResponse(405),
            (bool) preg_match('#^/api/v1/cron/unlock-timeout/(\d+)$#', $path, $m)
                => $method === 'POST'
                    ? ($this->cronApi?->unlockTimeout($req, (int) $m[1]) ?? $factory->createResponse(404))
                    : $factory->createResponse(405),
            $path === '/api/v1/cron/log'
                => $method === 'POST'
                    ? ($this->cronApi?->log($req) ?? $factory->createResponse(404))
                    : $factory->createResponse(405),
            $path === '/api/v1/cron/tasks/cleanup-sessions'
                => $method === 'POST'
                    ? ($this->cronApi?->cleanupSessions($req) ?? $factory->createResponse(404))
                    : $factory->createResponse(405),
            $path === '/api/v1/cron/tasks/cleanup-logs'
                => $method === 'POST'
                    ? ($this->cronApi?->cleanupLogs($req) ?? $factory->createResponse(404))
                    : $factory->createResponse(405),
            (bool) preg_match('#^/api/v1/cron/(\d+)/activity$#', $path, $m)
                => $method === 'GET'
                    ? ($this->cronApi?->activity((int) $m[1], $req) ?? $factory->createResponse(404))
                    : $factory->createResponse(405),
            default => null,
        };
    }

    private function jsonError(string $message, int $status): ResponseInterface
    {
        $factory = $this->factory ?? new Psr17Factory();

        return (new \App\Shared\Infrastructure\Http\ApiJsonResponder($factory))->error($message, $status);
    }
}
