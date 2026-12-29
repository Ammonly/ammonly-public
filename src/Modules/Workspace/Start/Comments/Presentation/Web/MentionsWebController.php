<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentMentionsQueryServiceInterface;
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Web Controller rendering the full Mentions Inbox page (/mentions).
 *
 * @package App\Modules\Workspace\Start\Comments\Presentation\Web
 */
final readonly class MentionsWebController
{
    private const string PAGE_TITLE_KEY = 'comments.mentions_inbox_title';
    private const string DEFAULT_PAGE_TITLE = 'Comment Mentions';

    /**
     * MentionsWebController constructor.
     *
     * @param (Closure(string, string): string)|null $translator
     */
    public function __construct(
        private TwigEnvironment $twig,
        private CommentMentionsQueryServiceInterface $mentionsService,
        private Psr17Factory $psr17Factory,
        private ?Closure $translator = null,
    ) {
    }

    /**
     * Renders full Mentions Inbox communication center.
     */
    public function actionIndex(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if ($ctx->actorUserId <= 0) {
            $resp = $this->psr17Factory->createResponse(302);
            return $resp->withHeader('Location', '/login');
        }

        $params = $request->getQueryParams();
        $scope = (string) ($params['scope'] ?? 'unread');
        $query = (string) ($params['q'] ?? '');

        $inbox = $this->mentionsService->getInbox($ctx->actorUserId, $scope, $query, 50, 0, $ctx);

        $html = $this->twig->render('modules/comments/mentions_inbox.twig', [
            'inbox'        => $inbox,
            'active_scope' => $scope,
            'search_query' => $query,
            'pageTitle'    => $this->resolvePageTitle(),
            'unread_count' => $inbox->unreadCount,
        ]);

        $response = $this->psr17Factory->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private function resolvePageTitle(): string
    {
        if ($this->translator !== null) {
            $translated = trim((string) ($this->translator)(self::PAGE_TITLE_KEY, self::DEFAULT_PAGE_TITLE));
            return $translated !== '' && $translated !== self::PAGE_TITLE_KEY
                ? $translated
                : self::DEFAULT_PAGE_TITLE;
        }

        $twigTrans = $this->twig->getFilter('trans')?->getCallable();
        if (is_callable($twigTrans)) {
            $translated = trim((string) $twigTrans(self::PAGE_TITLE_KEY, 'app'));
            if ($translated !== '' && $translated !== self::PAGE_TITLE_KEY) {
                return $translated;
            }
        }

        return self::DEFAULT_PAGE_TITLE;
    }
}
