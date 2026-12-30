<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Presentation\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\MenuRouteNodeInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Extended tier-agnostic Presentation contract supporting the full Ammonly CMS
 * catalog of predefined menu views across all 4 tiers (`p_`, `h_`, `c_`, `s_`).
 */
interface ExtendedCmsRouteActionHandlerInterface extends CmsRouteActionHandlerInterface
{
    public function landingPage(
        ServerRequestInterface $request,
        ?MenuRouteNodeInterface $route = null,
        ?int $tplId = null
    ): ResponseInterface;

    public function categoryFaq(
        ServerRequestInterface $request,
        string $slug,
        ?int $tplId = null,
        string $sort = 'manual_order',
        ?int $catId = null
    ): ResponseInterface;

    public function taggedItems(
        ServerRequestInterface $request,
        ?string $tagSlug = null,
        ?int $tplId = null
    ): ResponseInterface;

    public function archivedArticles(
        ServerRequestInterface $request,
        ?int $year = null,
        ?int $month = null,
        ?int $tplId = null
    ): ResponseInterface;

    public function contactCard(
        ServerRequestInterface $request,
        ?MenuRouteNodeInterface $route = null,
        ?int $tplId = null
    ): ResponseInterface;

    public function cmsForm(
        ServerRequestInterface $request,
        ?MenuRouteNodeInterface $route = null,
        ?int $tplId = null
    ): ResponseInterface;

    public function downloadContactVcard(
        ServerRequestInterface $request,
        int $menuItemId
    ): ResponseInterface;

    public function directoryCards(
        ServerRequestInterface $request,
        string $slug = '',
        ?int $tplId = null,
        string $sort = 'manual_order',
        ?int $catId = null
    ): ResponseInterface;

    public function smartSearch(
        ServerRequestInterface $request,
        ?MenuRouteNodeInterface $route = null,
        ?int $tplId = null
    ): ResponseInterface;
}
