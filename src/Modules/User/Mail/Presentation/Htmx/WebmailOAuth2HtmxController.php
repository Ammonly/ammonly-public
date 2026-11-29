<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Application\Service\Auth\WebmailOAuth2PkceFlowService;
use App\Modules\Mail\Application\Service\WebmailAuthService;
use App\Modules\Mail\Domain\Exception\WebmailAuthException;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * HTMX / Web Redirect Controller for OAuth 2.0 Authorization Code + PKCE (`XOAUTH2`) Mailbox Linking.
 */
final readonly class WebmailOAuth2HtmxController
{
    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthService $authService,
        private MailRepositoryInterface $mailRepo,
        private ?EncryptionServiceInterface $encryption = null,
        private ?WebmailOAuth2PkceFlowService $pkceFlowService = null,
        private ?SessionInterface $session = null,
    ) {
    }

    /**
     * GET /htmx/mail/oauth2/authorize?mailbox_id={id}
     */
    public function authorize(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $mailboxId = (int) ($request->getQueryParams()['mailbox_id'] ?? 0);
        $flow = $this->resolvePkceFlow();
        if ($userId <= 0 || $mailboxId <= 0 || $flow === null) {
            return $this->renderAlert('danger', 'OAuth 2.0 authorization is unavailable.', 400);
        }

        try {
            $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
            $server = $this->mailRepo->findMailServerById($mailbox->mailServerId);
            $authUrl = $flow->beginAuthorization($mailbox, $server, $userId, $this->resolveTierBasePath($request));
            $response = $request->hasHeader('HX-Request')
                ? $this->responseFactory->createResponse(200)->withHeader('HX-Redirect', $authUrl)
                : $this->responseFactory->createResponse(302)->withHeader('Location', $authUrl);
        } catch (WebmailAuthException $e) {
            error_log('[WebmailOAuth2HtmxController] authorize denied: ' . $e->getMessage());
            $response = $this->renderAlert('danger', $e->getMessage(), 403);
        } catch (Exception $e) {
            error_log('[WebmailOAuth2HtmxController] authorize error: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Failed to start OAuth 2.0 authorization flow.', 400);
        }

        return $response;
    }

    /**
     * GET /htmx/mail/oauth2/callback?code=...&state=...
     */
    public function callback(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $params = $request->getQueryParams();
        $flow = $this->resolvePkceFlow();
        if ($userId <= 0 || $flow === null) {
            return $this->renderAlert('danger', 'OAuth 2.0 callback cannot be processed.', 400);
        }

        try {
            $mailboxId = $flow->completeCallback(
                (string) ($params['code'] ?? ''),
                (string) ($params['state'] ?? ''),
                $userId
            );
            $target = $this->resolveTierBasePath($request) . '/mail?mailbox_id=' . $mailboxId;
            $response = $this->responseFactory->createResponse(302)->withHeader('Location', $target);
        } catch (WebmailAuthException $e) {
            error_log('[WebmailOAuth2HtmxController] callback denied: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'OAuth 2.0 authorization failed or expired.', 403);
        } catch (Exception $e) {
            error_log('[WebmailOAuth2HtmxController] callback error: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Failed to complete OAuth 2.0 token exchange.', 400);
        }

        return $response;
    }

    private function resolvePkceFlow(): ?WebmailOAuth2PkceFlowService
    {
        if ($this->pkceFlowService !== null) {
            return $this->pkceFlowService;
        }

        return $this->encryption !== null
            ? new WebmailOAuth2PkceFlowService($this->encryption, null, null, null, null, $this->session)
            : null;
    }

    private function resolveTierBasePath(ServerRequestInterface $request): string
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

    private function renderAlert(string $type, string $message, int $status): ResponseInterface
    {
        $html = $this->twig->render('mail/webmail/partials/alert.twig', [
            'type'    => $type,
            'message' => $message,
            'class'   => 'm-3',
        ]);
        $resp = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $resp->getBody()->write($html);

        return $resp;
    }
}
