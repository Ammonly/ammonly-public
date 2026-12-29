<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailContextAssociationServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailContextWorkspaceResolverInterface;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Handles Webmail HTMX interactions for message CRM relations bar, drawer, links, and search.
 *
 * @package App\Modules\Workspace\Desk\Emails\Presentation\Htmx
 */
final readonly class WebmailMessageRelationsHtmxController
{
    private const string TEMPLATE_RELATIONS_BAR = 'mail/webmail/partials/message_relations_bar.twig';
    private const string TEMPLATE_RELATIONS_SEARCH = 'mail/webmail/partials/message_relations_search_results.twig';

    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private ?EmailContextAssociationServiceInterface $associationService = null,
        private ?EmailContextWorkspaceResolverInterface $crmResolver = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /** Renders asynchronous CRM context associations bar. */
    public function messageRelations(ServerRequestInterface $request): ResponseInterface
    {
        return $this->renderDetectedRelations($request, false);
    }

    /**
     * Resolves initial CRM relation context inline for message preview (eliminating a separate HTMX load round-trip).
     *
     * @return array<string, mixed>|null
     */
    public function resolveInlineRelationsContext(
        ?ServerRequestInterface $request,
        int $mailboxId,
        string $folder,
        string $uid,
        int $userId,
    ): ?array {
        if ($this->associationService === null || $mailboxId <= 0 || $uid === '') {
            return null;
        }
        try {
            $ctx = $request !== null ? $this->resolvePermissionContext($request) : null;
            $assoc = $this->associationService->detectAndAssociate($mailboxId, $folder, $uid, $userId, false, $ctx);

            return array_merge($assoc, [
                'base_path' => $this->resolveBasePath($request),
                'mailbox_id' => $mailboxId, 'folder' => $folder, 'uid' => $uid, 'rechecked' => false,
            ]);
        } catch (Exception $e) {
            error_log('[WebmailMessageRelationsHtmxController] inline detectAndAssociate failed: ' . $e->getMessage());
            return null;
        }
    }

    /** Forces re-detection of CRM associations from message headers and body. */
    public function messageRelationsDetect(ServerRequestInterface $request): ResponseInterface
    {
        return $this->renderDetectedRelations($request, true);
    }

    private function renderDetectedRelations(
        ServerRequestInterface $request,
        bool $forceRefresh
    ): ResponseInterface {
        $userId = (int) $this->currentUser->getId();
        $parsedBody = RequestValidationService::extractBody($request);
        $queryParams = $request->getQueryParams();
        $mailboxId = (int) ($parsedBody['mailbox_id'] ?? $queryParams['mailbox_id'] ?? 0);
        $folder = trim((string) ($parsedBody['folder'] ?? $queryParams['folder'] ?? 'INBOX'));
        $uid = (string) ($parsedBody['uid'] ?? $queryParams['uid'] ?? '');
        $context = $this->resolvePermissionContext($request);

        if ($mailboxId <= 0 || $uid === '' || $this->associationService === null) {
            return $this->htmlResponse('');
        }

        try {
            $associations = $this->associationService->detectAndAssociate(
                $mailboxId,
                $folder,
                $uid,
                $userId,
                $forceRefresh,
                $context
            );
            $html = $this->twig->render(self::TEMPLATE_RELATIONS_BAR, array_merge($associations, [
                'base_path'  => $this->resolveBasePath($request),
                'mailbox_id' => $mailboxId,
                'folder'     => $folder,
                'uid'        => $uid,
                'rechecked'  => $forceRefresh,
            ]));

            return $this->htmlResponse($html);
        } catch (Exception $e) {
            error_log('[WebmailMessageRelationsHtmxController] detectAndAssociate failed: ' . $e->getMessage());
            return $this->htmlResponse('');
        }
    }

    /** Manually links a specific CRM record to the email message. */
    public function messageRelationsLink(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $parsedBody = RequestValidationService::extractBody($request);
        $queryParams = $request->getQueryParams();

        $mailboxId = (int) ($parsedBody['mailbox_id'] ?? $queryParams['mailbox_id'] ?? 0);
        $folder    = trim((string) ($parsedBody['folder'] ?? $queryParams['folder'] ?? 'INBOX'));
        $uid       = (string) ($parsedBody['uid'] ?? $queryParams['uid'] ?? '');
        $type      = (string) ($parsedBody['type'] ?? $queryParams['type'] ?? '');
        $recordId  = (int) ($parsedBody['record_id'] ?? $queryParams['record_id'] ?? 0);
        $context   = $this->resolvePermissionContext($request);

        if ($mailboxId <= 0 || $uid === '' || $type === '' || $recordId <= 0 || $this->associationService === null) {
            return $this->htmlResponse('');
        }

        try {
            $associations = $this->associationService->linkRelation(
                $mailboxId,
                $folder,
                $uid,
                $type,
                $recordId,
                $userId,
                $context
            );
            $html = $this->twig->render(self::TEMPLATE_RELATIONS_BAR, array_merge($associations, [
                'base_path'  => $this->resolveBasePath($request),
                'mailbox_id' => $mailboxId,
                'folder'     => $folder,
                'uid'        => $uid,
                'rechecked'  => false,
            ]));

            return $this->htmlResponse($html);
        } catch (Exception $e) {
            error_log('[WebmailMessageRelationsHtmxController] linkRelation failed: ' . $e->getMessage());
            return $this->htmlResponse('');
        }
    }

    /** Unlinks specific CRM relation from message record. */
    public function messageRelationsUnlink(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $parsedBody = RequestValidationService::extractBody($request);
        $queryParams = $request->getQueryParams();

        $mailboxId = (int) ($parsedBody['mailbox_id'] ?? $queryParams['mailbox_id'] ?? 0);
        $folder    = trim((string) ($parsedBody['folder'] ?? $queryParams['folder'] ?? 'INBOX'));
        $uid       = (string) ($parsedBody['uid'] ?? $queryParams['uid'] ?? '');
        $type      = (string) ($parsedBody['type'] ?? $queryParams['type'] ?? 'all');
        $context   = $this->resolvePermissionContext($request);

        if ($mailboxId <= 0 || $uid === '' || $this->associationService === null) {
            return $this->htmlResponse('');
        }

        try {
            $associations = $this->associationService->unlinkRelation(
                $mailboxId, $folder, $uid, $type, $userId, $context
            );
            $html = $this->twig->render(self::TEMPLATE_RELATIONS_BAR, array_merge($associations, [
                'base_path'  => $this->resolveBasePath($request),
                'mailbox_id' => $mailboxId,
                'folder'     => $folder,
                'uid'        => $uid,
                'rechecked'  => false,
            ]));

            return $this->htmlResponse($html);
        } catch (Exception $e) {
            error_log('[WebmailMessageRelationsHtmxController] unlinkRelation failed: ' . $e->getMessage());
            return $this->htmlResponse('');
        }
    }

    /** Searches candidates for manual CRM association typeahead (single module or unified `all` omnibox). */
    public function messageRelationsSearch(ServerRequestInterface $request): ResponseInterface
    {
        $queryParams = $request->getQueryParams();
        $type      = trim((string) ($queryParams['type'] ?? 'all')) ?: 'all';
        $query     = trim((string) ($queryParams['q'] ?? $queryParams['query'] ?? ''));
        $mailboxId = (int) ($queryParams['mailbox_id'] ?? 0);
        $folder    = trim((string) ($queryParams['folder'] ?? 'INBOX'));
        $uid       = (string) ($queryParams['uid'] ?? '');
        $view      = trim((string) ($queryParams['view'] ?? 'bar'));
        $context   = $this->resolvePermissionContext($request);

        if ($this->crmResolver === null || $query === '' || $context === null || !$context->isAuthenticated()) {
            return $this->htmlResponse('');
        }

        try {
            $limit = $type === 'all' ? 12 : 8;
            $candidates = $this->crmResolver->searchCandidates($type, $query, $limit, $context);
            $html = $this->twig->render(self::TEMPLATE_RELATIONS_SEARCH, [
                'base_path'  => $this->resolveBasePath($request),
                'candidates' => $candidates,
                'mailbox_id' => $mailboxId,
                'folder'     => $folder,
                'uid'        => $uid,
                'view'       => $view,
            ]);

            return $this->htmlResponse($html);
        } catch (Exception $e) {
            error_log('[WebmailMessageRelationsHtmxController] messageRelationsSearch failed: ' . $e->getMessage());
            return $this->htmlResponse('');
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

    private function resolveBasePath(?ServerRequestInterface $request): string
    {
        if ($request !== null) {
            $attr = $request->getAttribute('base_path');
            if (is_string($attr)) {
                return rtrim($attr, '/');
            }
            $hxPath = (string) parse_url($request->getHeaderLine('HX-Current-URL'), PHP_URL_PATH);
            $tierAlt = implode('|', array_map(
                static fn(string $n): string => preg_quote($n, '#'),
                \App\Core\Tier\Domain\Service\TierRegistry::names()
            ));
            foreach ([$request->getUri()->getPath(), $hxPath] as $p) {
                if ($tierAlt !== '' && preg_match('#^/(' . $tierAlt . ')(?=/|$)#i', $p, $m) === 1) {
                    return '/' . strtolower($m[1]);
                }
            }
        }
        $global = $this->twig->getGlobals()['base_path'] ?? '';

        return is_string($global) ? rtrim($global, '/') : '';
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);
        return $response;
    }
}
