<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Presentation\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Tier-agnostic Presentation contract for Web controllers rendering CMS articles,
 * Knowledge Base category hubs, category blogs/lists, and featured articles on any tier.
 */
interface CmsRouteActionHandlerInterface
{
    public function show(ServerRequestInterface $req, string $slug, ?int $tplId = null): ResponseInterface;

    public function showById(ServerRequestInterface $req, int $pageId, ?int $tplId = null): ResponseInterface;

    public function categoryBlog(
        ServerRequestInterface $req,
        string $slug,
        ?int $tplId = null,
        string $sort = 'publish_desc',
        ?int $catId = null
    ): ResponseInterface;

    public function categoryList(
        ServerRequestInterface $req,
        string $slug,
        ?int $tplId = null,
        string $sort = 'title_asc',
        ?int $catId = null
    ): ResponseInterface;

    public function categoryTreeHub(
        ServerRequestInterface $req,
        string $slug,
        ?int $tplId = null,
        string $sort = 'publish_desc',
        ?int $catId = null
    ): ResponseInterface;

    public function featuredArticles(ServerRequestInterface $request, ?int $tplId = null): ResponseInterface;
}
