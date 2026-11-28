<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Comments\Presentation\Htmx\CommentsHtmxController;
use App\Modules\Comments\Presentation\Htmx\MentionsHtmxController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class HtmxCommentsRouteHandler implements RequestHandlerInterface
{
    public function __construct(
        private ?CommentsHtmxController $ctrl,
        private ?MentionsHtmxController $mentionsCtrl,
        private string $path,
        private Psr17Factory $psr17,
        private PermissionContextFactory $contextFactory
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (str_starts_with($this->path, '/htmx/comments/mentions')) {
            return $this->handleMentionsRoute($request);
        }
        if ($this->ctrl === null) {
            return $this->psr17->createResponse(404);
        }
        $res = $this->handleCommentCrud($request) ?? $this->handleCommentModification($request);
        return $res ?? $this->psr17->createResponse(404);
    }

    private function handleMentionsRoute(ServerRequestInterface $req): ResponseInterface
    {
        if ($this->mentionsCtrl === null) {
            return $this->psr17->createResponse(404);
        }
        $ctx = $this->contextFactory->createFromRequest($req);
        $res = $this->resolveMentionsResponse($req, $ctx);
        return $res ?? $this->psr17->createResponse(404);
    }

    private function resolveMentionsResponse(
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        $isPost = strtoupper($req->getMethod()) === 'POST';

        return match (true) {
            $this->path === '/htmx/comments/mentions' => $this->mentionsCtrl->actionList($req, $ctx),
            $this->path === '/htmx/comments/mentions/mark-all-read' => $isPost
                ? $this->mentionsCtrl->actionMarkAllRead($req, $ctx)
                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
            (bool) preg_match('#^/htmx/comments/mentions/(\d+)/mark-read$#', $this->path, $m) => $isPost
                ? $this->mentionsCtrl->actionMarkRead($req, (int) $m[1], $ctx)
                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
            default => null,
        };
    }

    private function handleCommentCrud(ServerRequestInterface $req): ?ResponseInterface
    {
        if ($this->path === '/htmx/comments/autocomplete') {
            return $this->ctrl->actionAutocomplete($req);
        }
        if (preg_match('#^/htmx/comments/([a-zA-Z0-9_-]+)/(\d+)$#', $this->path, $m)) {
            return $req->getMethod() === 'POST'
                ? $this->ctrl->actionCreate($req, $m[1], (int) $m[2])
                : $this->ctrl->actionStream($req, $m[1], (int) $m[2]);
        }
        return null;
    }

    private function handleCommentModification(ServerRequestInterface $req): ?ResponseInterface
    {
        if (
            preg_match('#^/htmx/comments/(\d+)/toggle-pin$#', $this->path, $m)
            && $req->getMethod() === 'POST'
        ) {
            return $this->ctrl->actionTogglePin($req, (int) $m[1]);
        }
        if (
            preg_match('#^/htmx/comments/(\d+)/toggle-verify$#', $this->path, $m)
            && $req->getMethod() === 'POST'
        ) {
            return $this->ctrl->actionToggleVerify($req, (int) $m[1]);
        }
        return (
            preg_match('#^/htmx/comments/(\d+)(?:/delete)?$#', $this->path, $m)
            && in_array($req->getMethod(), ['DELETE', 'POST'], true)
        ) ? $this->ctrl->actionDelete($req, (int) $m[1]) : null;
    }
}
