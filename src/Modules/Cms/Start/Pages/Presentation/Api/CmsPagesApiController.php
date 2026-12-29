<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Pages\Application\Service\CmsPageService;
use App\Modules\Cms\Start\Pages\Domain\Model\CmsPage;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * REST API controller exposing public storefront CMS pages and policy data with view_access filtering.
 *
 * @package App\Modules\Cms\Start\Pages\Presentation\Api
 */
final readonly class CmsPagesApiController
{
    use ApiResponseTrait;

    private const int DEFAULT_PER_PAGE = 25;
    private const int MAX_PER_PAGE = 100;

    private CmsViewAccessPolicy $viewAccessPolicy;

    public function __construct(
        private CmsPageService $pageService,
        private ResponseFactoryInterface $responseFactory,
        ?CmsViewAccessPolicy $viewAccessPolicy = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?CmsCatalogService $catalogService = null
    ) {
        $this->viewAccessPolicy = $viewAccessPolicy ?? new CmsViewAccessPolicy();
    }

    /**
     * Retrieves paginated active pages accessible to the caller without full body HTML or internal ownership fields.
     */
    public function list(?ServerRequestInterface $request = null): ResponseInterface
    {
        $visitorCtx = $this->resolveVisitorContext($request);
        $allCategories = $this->catalogService?->getAllCategories() ?? [];
        $accessible = array_values(array_filter(
            $this->pageService->getNavigationPages(),
            fn(CmsPage $p): bool => $this->isPageAccessible($p, $allCategories, $visitorCtx)
        ));
        $query = $request?->getQueryParams() ?? [];
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) ($query['per_page'] ?? self::DEFAULT_PER_PAGE)));
        $total = count($accessible);
        $paged = array_slice($accessible, ($page - 1) * $perPage, $perPage);
        $payload = [
            'success'  => true,
            'count'    => count($paged),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'data'     => array_map(static fn(CmsPage $p): array => $p->toPublicSummaryArray(), $paged),
        ];

        return $this->createJsonResponse($payload, 200);
    }

    /**
     * Retrieves details and HTML content of a single page by slug when permitted by view_access.
     */
    public function detail(string $slug, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $page = $this->pageService->getPageBySlug($slug);
        $visitorCtx = $this->resolveVisitorContext($request);
        $allCategories = $this->catalogService?->getAllCategories() ?? [];
        if ($page === null || !$this->isPageAccessible($page, $allCategories, $visitorCtx)) {
            return $this->createJsonResponse([
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'Page not found.'],
                'slug'    => $slug,
            ], 404);
        }

        return $this->createJsonResponse([
            'success' => true,
            'data'    => $page->toPublicDetailArray(),
        ], 200);
    }

    /**
     * @param list<\App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category> $allCategories
     * @param array{is_authenticated: bool, user_id: ?int}          $visitorCtx
     */
    private function isPageAccessible(CmsPage $page, array $allCategories, array $visitorCtx): bool
    {
        if (!$this->viewAccessPolicy->canAccess($page->viewAccess, $visitorCtx, $page->toAccessRow())) {
            return false;
        }
        if ($this->catalogService === null) {
            return true;
        }

        return $this->catalogService->isCategoryIdAccessible(
            $page->categoryId,
            $allCategories,
            $this->viewAccessPolicy,
            $visitorCtx
        );
    }

    /**
     * @return array{is_authenticated: bool, user_id: ?int}
     */
    private function resolveVisitorContext(?ServerRequestInterface $request): array
    {
        if ($request === null) {
            return ['is_authenticated' => false, 'user_id' => null];
        }
        $customerId = ($this->sessionManager ?? new CmsCustomerSessionManager())
            ->getAuthenticatedCustomerId($request, $this->session);

        return ['is_authenticated' => $customerId !== null, 'user_id' => $customerId];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createJsonResponse(array $data, int $statusCode): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, $data, $statusCode)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
