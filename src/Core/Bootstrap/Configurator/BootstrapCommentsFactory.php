<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentAttachmentService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentHierarchyRollupService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentMentionParserService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentMentionsQueryService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentService;
use App\Modules\Workspace\Start\Comments\Infrastructure\Repository\SqlCommentRepository;
use App\Modules\Workspace\Start\Comments\Presentation\Api\CommentsApiController;
use App\Modules\Workspace\Start\Comments\Presentation\Htmx\CommentsHtmxController;
use App\Modules\Workspace\Start\Comments\Presentation\Htmx\MentionsHtmxController;
use App\Modules\Workspace\Start\Comments\Presentation\Web\CommentAttachmentDownloadWebController;
use App\Modules\Workspace\Start\Comments\Presentation\Web\MentionsWebController;

/**
 * Factory for configuring and instantiating the Comments and Mentions subsystem.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class BootstrapCommentsFactory
{
    /**
     * @return array{
     *     0: CommentService,
     *     1: CommentMentionsQueryService,
     *     2: CommentsApiController,
     *     3: CommentsHtmxController,
     *     4: MentionsWebController,
     *     5: MentionsHtmxController,
     *     6: CommentAttachmentDownloadWebController
     * }
     */
    public function createCommentsSubsystem(
        BootstrapEngineContext $context,
        ?PermissionGuard $permissionGuard = null,
        ?UniversalCrudService $crudService = null,
    ): array {
        $sqlCommentRepo = new SqlCommentRepository(
            $context->pdo,
            null,
            $context->prefix,
            null,
            null,
            $permissionGuard
        );
        $commentRollupService = new CommentHierarchyRollupService($context->pdo, $context->prefix);
        $commentMentionParser = new CommentMentionParserService();
        $commentAttachmentService = new CommentAttachmentService(
            $sqlCommentRepo,
            null,
            $context->appProfile,
            null,
            $context->pdo
        );
        $commentService = new CommentService(
            $sqlCommentRepo,
            $commentRollupService,
            $commentAttachmentService,
            $commentMentionParser
        );
        $commentMentionsQueryService = new CommentMentionsQueryService(
            $context->pdo,
            $commentMentionParser,
            null,
            $context->prefix,
            null,
            null,
            $permissionGuard
        );
        $commentsApiController = new CommentsApiController(
            $commentService,
            $context->psr17Factory,
            null,
            null,
            $commentMentionsQueryService,
            $context->pdo,
            null,
            $permissionGuard,
            $crudService
        );
        $permissionContextFactory = $context->contextFactory
            ?? new PermissionContextFactory($context->session, $context->pdo, $context->appProfile);
        $commentsHtmxController = new CommentsHtmxController(
            $commentService,
            $context->twig,
            $context->psr17Factory,
            $permissionContextFactory,
            $commentsApiController,
            $permissionGuard,
            $crudService
        );
        $mentionsWebController = new MentionsWebController(
            $context->twig,
            $commentMentionsQueryService,
            $context->psr17Factory
        );
        $mentionsHtmxController = new MentionsHtmxController(
            $context->twig,
            $commentMentionsQueryService,
            $context->psr17Factory
        );
        $commentAttachmentDownloadWebController = new CommentAttachmentDownloadWebController(
            $commentService,
            $commentAttachmentService,
            $permissionGuard,
            $crudService,
            $context->pdo
        );

        return [
            $commentService,
            $commentMentionsQueryService,
            $commentsApiController,
            $commentsHtmxController,
            $mentionsWebController,
            $mentionsHtmxController,
            $commentAttachmentDownloadWebController,
        ];
    }
}
