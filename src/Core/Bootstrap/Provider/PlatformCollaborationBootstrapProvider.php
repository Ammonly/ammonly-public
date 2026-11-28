<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Search\Application\Service\GlobalSearchService;
use App\Modules\Calendar\Application\Service\CalendarIcsGenerator;
use App\Modules\Calendar\Application\Service\CalendarInvitationService;
use App\Modules\Calendar\Application\Service\CalendarRsvpTokenService;
use App\Modules\Calendar\Presentation\Web\CalendarRsvpWebController;
use App\Modules\Comments\Application\Service\CommentAttachmentService;
use App\Modules\Comments\Application\Service\CommentHierarchyRollupService;
use App\Modules\Comments\Application\Service\CommentMentionParserService;
use App\Modules\Comments\Application\Service\CommentMentionsQueryService;
use App\Modules\Comments\Application\Service\CommentService;
use App\Modules\Comments\Infrastructure\Repository\SqlCommentRepository;
use App\Modules\Comments\Presentation\Api\CommentsApiController;
use App\Modules\Comments\Presentation\Htmx\CommentsHtmxController;
use App\Modules\Comments\Presentation\Htmx\MentionsHtmxController;
use App\Modules\Comments\Presentation\Web\CommentAttachmentDownloadWebController;
use App\Modules\Comments\Presentation\Web\MentionsWebController;
use App\Modules\Mail\Infrastructure\Repository\SqlMailRepository;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Session\SessionInterface;

/**
 * Bootstrap provider for collaboration subsystems: comments, mentions and calendar RSVP.
 */
final readonly class PlatformCollaborationBootstrapProvider
{
    public function __construct(
        private Psr17Factory $psr17Factory,
        private SessionInterface $session,
        private SqlUserRepository $userRepository,
    ) {
    }

    /**
     * Initializes comment system services, controllers and HTMX endpoints.
     *
     * @return array{
     *     comments_api: CommentsApiController,
     *     comments_htmx: CommentsHtmxController,
     *     mentions_web: MentionsWebController,
     *     mentions_htmx: MentionsHtmxController,
     *     attachment_download_web: CommentAttachmentDownloadWebController
     * }
     */
    public function initializeComments(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        GlobalSearchService $globalSearchService,
        ?string $basePath,
        ?UniversalCrudService $crudService = null,
    ): array {
        $baseDir = $basePath ?? dirname(__DIR__, 4);
        $guard = $crudService?->getGuard() ?? (isset($sec->permissionGuard) ? $sec->permissionGuard : null);
        $commentsRepo = new SqlCommentRepository($pdo, null, $prefix, null, null, $guard);
        $hierarchyRollup = new CommentHierarchyRollupService($pdo, $prefix);
        $mentionParser = new CommentMentionParserService();
        $commentAttachmentService = new CommentAttachmentService($commentsRepo, $baseDir);
        $commentService = new CommentService(
            $commentsRepo,
            $hierarchyRollup,
            $commentAttachmentService,
            $mentionParser
        );
        $commentsContextFactory = new PermissionContextFactory($this->session, $pdo);
        $commentMentionsQueryService = new CommentMentionsQueryService(
            $pdo,
            $mentionParser,
            null,
            $prefix,
            null,
            null,
            $guard
        );
        $commentsApiController = new CommentsApiController(
            $commentService,
            $this->psr17Factory,
            $this->userRepository,
            $globalSearchService,
            $commentMentionsQueryService,
            $pdo,
            null,
            $guard,
            $crudService
        );
        $commentsHtmxController = new CommentsHtmxController(
            $commentService,
            $sec->twig,
            $this->psr17Factory,
            $commentsContextFactory,
            $commentsApiController,
            $guard,
            $crudService
        );
        $mentionsWebController = new MentionsWebController(
            $sec->twig,
            $commentMentionsQueryService,
            $this->psr17Factory
        );
        $mentionsHtmxController = new MentionsHtmxController(
            $sec->twig,
            $commentMentionsQueryService,
            $this->psr17Factory
        );
        $downloadWebController = new CommentAttachmentDownloadWebController(
            $commentService,
            $commentAttachmentService,
            $guard,
            $crudService,
            $pdo
        );

        return [
            'comments_api'            => $commentsApiController,
            'comments_htmx'           => $commentsHtmxController,
            'mentions_web'            => $mentionsWebController,
            'mentions_htmx'           => $mentionsHtmxController,
            'attachment_download_web' => $downloadWebController,
        ];
    }

    /**
     * Initializes calendar RSVP token and invitation web controller.
     */
    public function initializeCalendarRsvp(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        SqlMailRepository $sqlMailRepo
    ): ?CalendarRsvpWebController {
        if ($pdo === null) {
            return null;
        }

        $icsGen = new CalendarIcsGenerator();
        $tokenSvc = new CalendarRsvpTokenService();
        $invSvc = new CalendarInvitationService(
            $icsGen,
            $tokenSvc,
            $sec->twig,
            $sqlMailRepo,
            $pdo,
            $prefix
        );

        return new CalendarRsvpWebController(
            $this->psr17Factory,
            $tokenSvc,
            $invSvc,
            $icsGen,
            $sec->twig
        );
    }
}
