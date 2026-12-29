<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Centralized CBAC Authorizer for Webmail HTMX and REST API endpoints.
 *
 * Delegates all authorization decisions strictly to PermissionGuard::canView()
 * and PermissionGuard::canAction() without hardcoded role or superuser checks.
 *
 * @package App\Modules\Workspace\Desk\Emails\Presentation\Security
 */
final readonly class WebmailPermissionAuthorizer
{
    public const string ACTION_SEND = 'webmail_send';
    public const string ACTION_FOLDER_MANAGE = 'webmail_folder_manage';
    public const string ACTION_MESSAGE_MANAGE = 'webmail_message_manage';
    public const string ACTION_RELATIONS = 'webmail_relations';
    public const string ACTION_ACCOUNT_MANAGE = 'webmail_account_manage';
    public const string ACTION_DOWNLOAD_ATTACHMENT = 'webmail_download_attachment';
    public const string ACTION_DOWNLOAD_RAW = 'webmail_download_raw';

    public function __construct(
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Resolves PermissionContext from request attributes or factory when available.
     */
    public function resolveContext(
        ServerRequestInterface $request,
        ?PermissionContext $explicitContext = null
    ): ?PermissionContext {
        if ($explicitContext !== null) {
            return $explicitContext;
        }

        $attr = $request->getAttribute('permission_context')
            ?? $request->getAttribute(PermissionContext::class);
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        $resolved = null;
        if ($this->contextFactory !== null) {
            $resolved = $this->contextFactory->createFromRequest($request);
        } elseif ($this->permissionGuard !== null && is_array($request->getAttribute('user'))) {
            $resolved = (new PermissionContextFactory())->createFromRequest($request);
        }

        return $resolved;
    }

    /**
     * Evaluates whether the actor may view the Webmail workspace.
     */
    public function canAccessWebmail(
        ServerRequestInterface $request,
        ?PermissionContext $explicitContext = null
    ): bool {
        $context = $this->resolveContext($request, $explicitContext);
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canView($context, 'webmail', 'webmail')
            || $this->permissionGuard->canView($context, 'emails', 'emails');
    }

    /**
     * Evaluates whether the actor may execute a specific Webmail capability action.
     */
    public function canPerformAction(
        ServerRequestInterface $request,
        string $webmailAction,
        string $fallbackCrudAction = 'edit',
        ?PermissionContext $explicitContext = null
    ): bool {
        $context = $this->resolveContext($request, $explicitContext);
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        if (!$this->canAccessWebmail($request, $context)) {
            return false;
        }

        return $this->permissionGuard->canAction($context, $webmailAction, 'webmail')
            || $this->permissionGuard->canAction($context, $webmailAction, null)
            || $this->permissionGuard->canAction($context, $fallbackCrudAction, 'webmail')
            || $this->permissionGuard->canAction($context, $fallbackCrudAction, 'emails');
    }

    /**
     * Creates a standardized HTTP 403 HTML alert response for HTMX partials.
     */
    public function createHtmxForbiddenResponse(
        ResponseFactoryInterface $responseFactory,
        string $message = 'Access denied: insufficient Webmail permissions.'
    ): ResponseInterface {
        $escaped = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<div class="alert alert-danger m-2 py-2 px-3 small" role="alert">'
            . '<i class="bi bi-shield-lock me-1" aria-hidden="true"></i>'
            . $escaped
            . '</div>';

        $response = $responseFactory->createResponse(403)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);

        return $response;
    }
}
