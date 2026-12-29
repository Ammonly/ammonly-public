<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Analytics\Application\Service\GoogleTagConfigResolver;
use App\Core\Analytics\Presentation\Block\GoogleTagPluginBlock;
use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Layout\Application\Service\ModuleDisplayConditionEvaluator;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Layout\Domain\Service\HeadScriptPluginNormalizer;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Modules\Panel\Start\Notifications\Infrastructure\Repository\SqlNotificationFeedRepository;
use App\Modules\Panel\Start\Notifications\Presentation\Block\NotificationBannerPluginBlock;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsCurrencyService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use App\Modules\Cms\Start\Pages\Application\Service\CmsPageService;
use App\Modules\Cms\Start\Banners\Presentation\Block\AnnouncementBarWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\ArticlePrevNextPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\ArticleTocPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\BrandMarqueeWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\BreadcrumbsPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CartIndicatorPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CategoriesTreeWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CheckoutTrustAndCrossSellPluginBlock;
use App\Modules\Cms\Start\Forms\Presentation\Block\ContactFormPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CustomHtmlWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\FaqAccordionWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\FeaturedProductsWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\FeaturePillarsWidgetBlock;
use App\Modules\Cms\Start\Banners\Presentation\Block\FlashSaleCountdownWidgetBlock;
use App\Modules\Cms\Start\Banners\Presentation\Block\HeroBannerWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\HomeMerchandisingTabsWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\LanguageSwitcherWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\LatestArticlesWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\LookbookHotspotsWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\MediaTextSplitWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\NavigationMenuPluginBlock;
use App\Modules\Cms\Start\Forms\Presentation\Block\NewsletterPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\PricingComparisonWidgetBlock;
use App\Modules\Cms\Start\Banners\Presentation\Block\PromoBannerWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\RecentlyViewedWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\ReleaseFeedWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\SearchBoxPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\ShippingPaymentMatrixPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\StoreIdentityWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\TestimonialsWidgetBlock;
use App\Modules\Cms\Start\Banners\Presentation\Block\UspBarWidgetBlock;
use App\Shared\Utils\JsonArrayHelper;
use DateTimeImmutable;
use PDO;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsIntegrationConfigRepository;
use App\Modules\Cms\Start\Settings\Application\Service\ReleaseFeedFetcherService;

/**
 * Resolves and renders database-backed storefront layout widgets (`s_core_layout_widgets`)
 * grouped by `position_code`, filtered by language, publication schedule, access policy, and menu assignment.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Service
 */
final readonly class CmsLayoutWidgetService
{
    private CmsViewAccessPolicy $accessPolicy;
    private SqlCmsLayoutRepository $repository;
    private string $widgetsTable;
    private ?\App\Core\Cms\Domain\Contract\RichMediaIntegrationProviderInterface $integrationProvider;

    public function __construct(
        PDO|SqlCmsLayoutRepository $pdoOrRepository,
        private ?CmsCatalogService $catalogService = null,
        private ?CmsPageService $pageService = null,
        ?CmsViewAccessPolicy $accessPolicy = null,
        ?string $widgetsTable = null,
        ?SqlCmsLayoutRepository $repository = null,
        private ?CmsConfigService $configService = null,
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
        ?\App\Core\Cms\Domain\Contract\RichMediaIntegrationProviderInterface $integrationProvider = null
    ) {
        $this->accessPolicy = $accessPolicy ?? new CmsViewAccessPolicy();
        $this->repository = $repository ?? (
            $pdoOrRepository instanceof SqlCmsLayoutRepository
                ? $pdoOrRepository
                : new SqlCmsLayoutRepository($pdoOrRepository)
        );
        $this->widgetsTable = ($widgetsTable !== null && trim($widgetsTable) !== '')
            ? trim($widgetsTable)
            : $this->repository->getTablePrefix() . 'core_layout_widgets';
        $this->integrationProvider = $integrationProvider ?? (
            $pdoOrRepository instanceof PDO
                ? new SqlCmsIntegrationConfigRepository($pdoOrRepository)
                : null
        );
    }

    /**
     * Renders all active positions for the current language and visitor context.
     *
     * @param array<string, mixed> $visitorContext
     * @return array<string, string> Map of `position_code => renderedHtml`
     */
    public function renderAllPositions(
        string $languageCode = 'pl',
        ?int $activeMenuId = null,
        array $visitorContext = []
    ): array {
        $rows = $this->repository->fetchActiveWidgetsByLanguage($languageCode, $this->widgetsTable);
        $eligible = ModuleDisplayConditionEvaluator::deduplicateByAssociationKey(
            $this->filterEligibleRows($rows, $activeMenuId, $visitorContext),
            $languageCode
        );

        $positions = [];
        foreach ($eligible as $row) {
            $pos = trim((string) ($row['position_code'] ?? ''));
            if ($pos === '' || HeadScriptPluginNormalizer::isHeadPosition($pos)) {
                continue;
            }
            $html = $this->renderWidgetRow($row, $languageCode, $visitorContext);
            if ($html !== '') {
                $positions[$pos] = ($positions[$pos] ?? '') . $html;
            }
        }

        return $positions;
    }

    /**
     * Renders ONLY the requested layout position (`position_code`) on demand without querying or rendering others.
     *
     * @param array<string, mixed> $visitorContext
     */
    public function renderPosition(
        string $positionCode,
        string $languageCode = 'pl',
        ?int $activeMenuId = null,
        array $visitorContext = []
    ): string {
        $cleanPos = trim($positionCode);
        if ($cleanPos === '') {
            return '';
        }

        $rows = $this->repository->fetchActiveWidgetsByPositionAndLanguage(
            $cleanPos,
            $languageCode,
            $this->widgetsTable
        );
        $eligible = ModuleDisplayConditionEvaluator::deduplicateByAssociationKey(
            $this->filterEligibleRows($rows, $activeMenuId, $visitorContext),
            $languageCode
        );

        $output = '';
        foreach ($eligible as $row) {
            $output .= $this->renderWidgetRow($row, $languageCode, $visitorContext);
        }

        return $output;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>       $visitorContext
     * @return list<array<string, mixed>>
     */
    private function filterEligibleRows(
        array $rows,
        ?int $activeMenuId,
        array $visitorContext
    ): array {
        $now = new DateTimeImmutable();
        $visible = $this->accessPolicy->filterAccessibleEntities($rows, $visitorContext);
        $eligible = [];

        foreach ($visible as $row) {
            if (isset($row['is_active']) && (int) $row['is_active'] === 0) {
                continue;
            }
            if (!$this->isWithinPublishWindow($row, $now)) {
                continue;
            }
            if (!$this->matchesMenuAssignment($row, $activeMenuId, $visitorContext)) {
                continue;
            }
            $eligible[] = $row;
        }

        return $eligible;
    }

    /** @param array<string, mixed> $row */
    private function isWithinPublishWindow(array $row, DateTimeImmutable $now): bool
    {
        $up = isset($row['publish_up']) && is_string($row['publish_up']) ? trim($row['publish_up']) : '';
        if ($up !== '' && strtotime($up) !== false && $now->getTimestamp() < strtotime($up)) {
            return false;
        }
        $down = isset($row['publish_down']) && is_string($row['publish_down']) ? trim($row['publish_down']) : '';
        if ($down !== '' && strtotime($down) !== false && $now->getTimestamp() > strtotime($down)) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $visitorContext
     */
    private function matchesMenuAssignment(array $row, ?int $activeMenuId, array $visitorContext = []): bool
    {
        $params = !empty($row['params_json']) && is_string($row['params_json'])
            ? JsonArrayHelper::decode($row['params_json'])
            : [];
        $showOn = (string) ($params['show_on'] ?? 'both');
        if (!ModuleDisplayConditionEvaluator::matchesPageScope($showOn, $visitorContext)) {
            return false;
        }
        $mode = strtolower(trim((string) ($row['menu_assignment'] ?? 'all')));
        if ($mode === 'all' || $mode === '') {
            return true;
        }
        $rawIds = (string) ($row['assigned_menu_ids'] ?? '');
        $ids = preg_match_all('/\d+/', $rawIds, $m) > 0
            ? array_values(array_filter(array_map('intval', $m[0]), static fn(int $id): bool => $id > 0))
            : [];
        $includeChildren = !array_key_exists('include_child_items', $params) || (bool) $params['include_child_items'];
        $candidates = $includeChildren && is_array($visitorContext['menu_lineage_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $visitorContext['menu_lineage_ids'])))
            : [];
        if ($activeMenuId !== null && $activeMenuId > 0 && !in_array($activeMenuId, $candidates, true)) {
            array_unshift($candidates, $activeMenuId);
        }

        return match ($mode) {
            'none'     => false,
            'selected' => $candidates !== [] && $ids !== [] && array_intersect($candidates, $ids) !== [],
            'except'   => $candidates === [] || array_intersect($candidates, $ids) === [],
            default    => true,
        };
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $visitorContext
     */
    private function renderWidgetRow(array $row, string $languageCode, array $visitorContext = []): string
    {
        $blockClass = trim((string) ($row['block_class'] ?? 'CustomHtmlWidgetBlock'));
        $shortClass = str_contains($blockClass, '\\')
            ? substr($blockClass, strrpos($blockClass, '\\') + 1)
            : $blockClass;

        $params = !empty($row['params_json']) && is_string($row['params_json'])
            ? JsonArrayHelper::decode($row['params_json'])
            : [];
        if ($params === [] && !empty($row['config_json']) && is_string($row['config_json'])) {
            $params = JsonArrayHelper::decode($row['config_json']);
        }
        if (!empty($row['content_html']) && is_string($row['content_html']) && trim($row['content_html']) !== '') {
            $params['content_html'] = $row['content_html'];
            $params['html'] = $row['content_html'];
        }

        $showTitle = !isset($row['show_title']) || (int) $row['show_title'] === 1;
        $explicitTitle = array_key_exists('title', $params) && is_scalar($params['title'])
            ? (string) $params['title']
            : null;
        $runtimeHints = array_intersect_key($visitorContext, array_flip([
            'active_menu_category_id', 'active_category_id', 'current_path', 'current_slug', 'base_path',
            'headings', 'nav_pages', 'prev_page', 'next_page', 'page_kind',
        ]));
        $options = array_merge($params, $runtimeHints, [
            'title'           => $explicitTitle ?? ($showTitle ? (string) ($row['title'] ?? '') : ''),
            'show_title'      => $showTitle,
            'display_variant' => (string) ($row['display_variant'] ?? ($params['display_variant'] ?? 'default')),
            'chrome'          => (string) ($row['chrome'] ?? 'card'),
            'language_code'   => $languageCode,
            'visitor_context' => $visitorContext,
        ]);

        $block = $this->resolveBlockInstance($shortClass);

        return $block !== null ? $block->render($options) : '';
    }

    private function resolveBlockInstance(string $shortClass): ?BlockInterface
    {
        return match ($shortClass) {
            'NotificationBannerPluginBlock' => new NotificationBannerPluginBlock(
                new ActiveNotificationFeedService(
                    new SqlNotificationFeedRepository(
                        $this->repository->getPdo(),
                        $this->repository->getTablePrefix()
                    )
                )
            ),
            'AnnouncementBarWidgetBlock' => new AnnouncementBarWidgetBlock($this->twig, $this->translator),
            'HeroBannerWidgetBlock' => new HeroBannerWidgetBlock(
                $this->catalogService, $this->accessPolicy, null, $this->twig, $this->translator
            ),
            'FeaturePillarsWidgetBlock' => new FeaturePillarsWidgetBlock($this->twig),
            'PromoBannerWidgetBlock' => new PromoBannerWidgetBlock($this->twig),
            'UspBarWidgetBlock' => new UspBarWidgetBlock($this->twig),
            'BrandMarqueeWidgetBlock' => new BrandMarqueeWidgetBlock(
                $this->catalogService, $this->twig, $this->translator
            ),
            'TestimonialsWidgetBlock' => new TestimonialsWidgetBlock($this->twig, $this->translator),
            'RecentlyViewedWidgetBlock' => new RecentlyViewedWidgetBlock(
                $this->catalogService, $this->accessPolicy, $this->twig, $this->translator
            ),
            'FlashSaleCountdownWidgetBlock' => new FlashSaleCountdownWidgetBlock(
                $this->catalogService, $this->accessPolicy, $this->twig, $this->translator
            ),
            'FaqAccordionWidgetBlock' => new FaqAccordionWidgetBlock($this->twig, $this->translator),
            'MediaTextSplitWidgetBlock' => new MediaTextSplitWidgetBlock($this->twig),
            'LookbookHotspotsWidgetBlock' => new LookbookHotspotsWidgetBlock(
                $this->catalogService, $this->accessPolicy, $this->twig, $this->translator
            ),
            'HomeMerchandisingTabsWidgetBlock' => new HomeMerchandisingTabsWidgetBlock(
                $this->catalogService, $this->accessPolicy, $this->twig, $this->translator
            ),
            'CategoriesTreeWidgetBlock' => new CategoriesTreeWidgetBlock(
                $this->catalogService, $this->accessPolicy, $this->twig, $this->pageService, $this->hierarchyRouter
            ),
            'PricingComparisonWidgetBlock' => new PricingComparisonWidgetBlock(
                new CmsCurrencyService(null, $this->configService), $this->twig, $this->translator
            ),
            'LatestArticlesWidgetBlock' => new LatestArticlesWidgetBlock(
                $this->pageService, $this->catalogService, $this->accessPolicy, $this->twig, $this->hierarchyRouter
            ),
            'ReleaseFeedWidgetBlock' => new ReleaseFeedWidgetBlock(
                new ReleaseFeedFetcherService($this->integrationProvider),
                $this->twig, $this->translator
            ),
            'GoogleTagPluginBlock' => new GoogleTagPluginBlock(
                new GoogleTagConfigResolver($this->configService, $this->integrationProvider),
                $this->twig
            ),
            'FeaturedProductsWidgetBlock' => new FeaturedProductsWidgetBlock(
                $this->catalogService, $this->accessPolicy, $this->twig
            ),
            'LanguageSwitcherWidgetBlock' => new LanguageSwitcherWidgetBlock(),
            'GuestTemplateSwitcherPluginBlock' =>
                new \App\Modules\Panel\System\ViewTemplates\Presentation\Block\GuestTemplateSwitcherPluginBlock(
                    $this->twig,
                    $this->translator
                ),
            'CustomHtmlWidgetBlock' => new CustomHtmlWidgetBlock($this->configService),
            'ContactFormPluginBlock' => new ContactFormPluginBlock(
                $this->twig,
                $this->configService,
                $this->translator
            ),
            'StoreIdentityWidgetBlock' => new StoreIdentityWidgetBlock($this->configService, $this->translator),
            'ShippingPaymentMatrixPluginBlock' => new ShippingPaymentMatrixPluginBlock(
                $this->configService,
                $this->translator
            ),
            'NewsletterPluginBlock' => new NewsletterPluginBlock(
                $this->twig,
                $this->configService,
                null,
                $this->translator
            ),
            'B2bLeadModalPluginBlock' => new \App\Modules\Cms\Start\Forms\Presentation\Block\B2bLeadModalPluginBlock(
                $this->twig,
                $this->configService,
                null,
                $this->translator
            ),
            'ArticleTocPluginBlock' => new ArticleTocPluginBlock($this->translator),
            'ArticlePrevNextPluginBlock' => new ArticlePrevNextPluginBlock($this->translator),
            'BreadcrumbsPluginBlock' => new BreadcrumbsPluginBlock(),
            'CartIndicatorPluginBlock' => new CartIndicatorPluginBlock(),
            'NavigationMenuPluginBlock' => new NavigationMenuPluginBlock(),
            'SearchBoxPluginBlock' => new SearchBoxPluginBlock(),
            'CheckoutTrustAndCrossSellPluginBlock' => new CheckoutTrustAndCrossSellPluginBlock(
                $this->configService,
                $this->translator,
                $this->twig
            ),
            default => null,
        };
    }
}
