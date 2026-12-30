<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Analytics\Application\Service\GoogleTagConfigResolver;
use App\Core\Asset\PageAssetCollector;
use App\Core\Asset\TwigAssetExtension;
use App\Core\Content\Application\Service\CategoryHierarchyRouter;
use App\Core\Content\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Content\Domain\Contract\RichMediaIntegrationProviderInterface;
use App\Core\Content\Infrastructure\Repository\SqlTierFormSubmissionRepository;
use App\Core\Layout\Application\Service\ModuleCacheManager;
use App\Core\Layout\Application\Service\ModuleDisplayConditionEvaluator;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Layout\Domain\Contract\ConfigurableBlockInterface;
use App\Core\Layout\Domain\Service\HeadScriptPluginNormalizer;
use App\Core\Plugin\Application\Service\UnifiedPluginRegistry;
use App\Core\Plugin\Application\Validator\PluginParameterValidator;
use App\Core\Plugin\Domain\Model\PluginManifest;
use App\Core\Plugin\Infrastructure\Container\PluginBlockContainer;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Checkout\Infrastructure\Repository\SqlTierShippingAndPaymentMethodRepository;
use App\Core\Content\Pages\Application\Service\CmsPageService;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Application\Service\CmsCurrencyService;
use App\Core\Content\Settings\Application\Service\CmsShippingPaymentMatrixService;
use App\Core\Content\Settings\Application\Service\ReleaseFeedFetcherService;
use App\Core\Content\Settings\Infrastructure\Repository\SqlTierIntegrationConfigRepository;
use App\Core\Content\Settings\Infrastructure\Repository\SqlTierLayoutRepository;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Modules\Panel\Start\Notifications\Infrastructure\Repository\SqlNotificationFeedRepository;
use App\Shared\Utils\JsonArrayHelper;
use PDO;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Resolves and renders database-backed storefront layout widgets (`t3_core_layout_widgets`)
 * grouped by `position_code`, backed exclusively by `UnifiedPluginRegistry`, `PluginBlockContainer`,
 * `ModuleDisplayConditionEvaluator`, and `ModuleCacheManager` (`vary_by`).
 */
final readonly class CmsLayoutWidgetService
{
    private TierVisibilityAccessPolicy $accessPolicy;
    private SqlTierLayoutRepository $repository;
    private string $widgetsTable;
    private ?RichMediaIntegrationProviderInterface $integrationProvider;
    private UnifiedPluginRegistry $pluginRegistry;
    private PluginBlockContainer $blockContainer;
    private ModuleCacheManager $cacheManager;
    private ModuleDisplayConditionEvaluator $conditionEvaluator;

    public function __construct(
        PDO|SqlTierLayoutRepository $pdoOrRepository,
        private ?CmsCatalogService $catalogService = null,
        private ?CmsPageService $pageService = null,
        ?TierVisibilityAccessPolicy $accessPolicy = null,
        ?string $widgetsTable = null,
        ?SqlTierLayoutRepository $repository = null,
        private ?CmsConfigService $configService = null,
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
        ?RichMediaIntegrationProviderInterface $integrationProvider = null,
        private ?PowChallengeService $powChallengeService = null,
        ?UnifiedPluginRegistry $pluginRegistry = null,
        ?ModuleCacheManager $cacheManager = null,
    ) {
        $this->accessPolicy = $accessPolicy ?? new TierVisibilityAccessPolicy();
        $this->repository = $repository ?? (
            $pdoOrRepository instanceof SqlTierLayoutRepository
                ? $pdoOrRepository
                : new SqlTierLayoutRepository($pdoOrRepository)
        );
        $this->widgetsTable = ($widgetsTable !== null && trim($widgetsTable) !== '')
            ? trim($widgetsTable)
            : $this->repository->getTablePrefix() . 'core_layout_widgets';
        $this->integrationProvider = $integrationProvider ?? (
            $pdoOrRepository instanceof PDO
                ? new SqlTierIntegrationConfigRepository($pdoOrRepository)
                : null
        );
        $rootDir = TierRegistry::getRootDir();
        $this->pluginRegistry = $pluginRegistry ?? UnifiedPluginRegistry::forProject($rootDir, 'cms');
        $this->blockContainer = $this->buildRuntimeBlockContainer($rootDir);
        $this->cacheManager = $cacheManager ?? new ModuleCacheManager();
        $this->conditionEvaluator = new ModuleDisplayConditionEvaluator($this->accessPolicy);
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
        array $visitorContext = [],
    ): array {
        $rows = $this->repository->fetchActiveWidgetsByLanguage($languageCode, $this->widgetsTable);
        $eligible = ModuleDisplayConditionEvaluator::deduplicateByAssociationKey(
            $this->filterEligibleRows($rows, $activeMenuId, $visitorContext),
            $languageCode,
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
        array $visitorContext = [],
    ): string {
        $cleanPos = trim($positionCode);
        if ($cleanPos === '') {
            return '';
        }

        $rows = $this->repository->fetchActiveWidgetsByPositionAndLanguage(
            $cleanPos,
            $languageCode,
            $this->widgetsTable,
        );
        $eligible = ModuleDisplayConditionEvaluator::deduplicateByAssociationKey(
            $this->filterEligibleRows($rows, $activeMenuId, $visitorContext),
            $languageCode,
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
        array $visitorContext,
    ): array {
        $visible = $this->accessPolicy->filterAccessibleEntities($rows, $visitorContext);
        $evalCtx = $visitorContext + ['menu_item_id' => $activeMenuId ?? 0];
        $eligible = [];
        foreach ($visible as $row) {
            $inactive = (isset($row['is_active']) && (int) $row['is_active'] === 0)
                || (isset($row['special_access']) && (int) $row['special_access'] !== 1);
            if ($inactive) {
                continue;
            }
            $conds = $this->conditionEvaluator->buildConditionsFromPluginRow($row);
            unset($conds['view_access'], $conds['language_code']);
            if ($this->conditionEvaluator->shouldDisplay($conds, $evalCtx)) {
                $eligible[] = $row;
            }
        }

        return $eligible;
    }

    private function buildRuntimeBlockContainer(string $rootDir): PluginBlockContainer
    {
        $pdo = $this->repository->getPdo();
        $services = [
            PDO::class                             => $pdo,
            TierVisibilityAccessPolicy::class             => $this->accessPolicy,
            GoogleTagConfigResolver::class         => new GoogleTagConfigResolver(
                $this->configService,
                $this->integrationProvider,
            ),
            ReleaseFeedFetcherService::class       => new ReleaseFeedFetcherService($this->integrationProvider),
            CmsShippingPaymentMatrixService::class => new CmsShippingPaymentMatrixService(
                new SqlTierShippingAndPaymentMethodRepository($pdo),
            ),
            CmsFormSubmissionIntakeService::class  => new CmsFormSubmissionIntakeService(
                new SqlTierFormSubmissionRepository($pdo),
            ),
            ActiveNotificationFeedService::class   => new ActiveNotificationFeedService(
                new SqlNotificationFeedRepository($pdo, $this->repository->getTablePrefix()),
            ),
        ];
        if ($this->configService !== null) {
            $services[CmsCurrencyService::class] = new CmsCurrencyService($pdo, $this->configService);
        }
        foreach ([
            CmsCatalogService::class       => $this->catalogService,
            CmsPageService::class          => $this->pageService,
            CmsConfigService::class        => $this->configService,
            TwigEnvironment::class         => $this->twig,
            TranslatorInterface::class     => $this->translator,
            CategoryHierarchyRouter::class => $this->hierarchyRouter,
            PowChallengeService::class     => $this->powChallengeService,
        ] as $type => $instance) {
            if ($instance !== null) {
                $services[$type] = $instance;
            }
        }

        return PluginBlockContainer::forTier($rootDir, 'cms', $services);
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

        $manifest = $this->pluginRegistry->findForRecord($row);
        $sanitizedOpts = PluginParameterValidator::sanitizeIfDeclared($manifest, $options);
        $lookup = $manifest !== null ? $manifest->key : $blockClass;
        $block = $this->pluginRegistry->resolveBlockInstance($lookup, $this->blockContainer);
        if ($block === null) {
            return '';
        }

        return $this->renderWithManifestCache($block, $manifest, $shortClass, $sanitizedOpts, $visitorContext);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $visitorContext
     */
    private function renderWithManifestCache(
        BlockInterface $block,
        ?PluginManifest $manifest,
        string $shortClass,
        array $options,
        array $visitorContext,
    ): string {
        $defaultPolicy = $manifest !== null
            ? $manifest->cachePolicy
            : ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []];
        $policy = $block instanceof ConfigurableBlockInterface ? $block->getCachePolicy() : $defaultPolicy;
        if ($manifest !== null && $policy['mode'] === 'none' && $manifest->cachePolicy['mode'] !== 'none') {
            $policy = $manifest->cachePolicy;
        } elseif ($manifest !== null && $manifest->cachePolicy['vary_by'] !== []) {
            $policy['vary_by'] = $manifest->cachePolicy['vary_by'];
        }

        $variant = (string) ($options['display_variant'] ?? 'default');
        $keyClass = $manifest !== null ? $manifest->blockClass : $shortClass;
        $cacheKey = $this->cacheManager->buildKey($keyClass, $variant, $options, $policy, $visitorContext);
        $cached = $cacheKey !== null ? $this->cacheManager->get($cacheKey) : null;
        if ($cached !== null) {
            $this->enqueueManifestAssets($manifest);
            return $cached;
        }
        $html = $block->render($options);
        if ($html !== '') {
            $this->enqueueManifestAssets($manifest);
            if ($cacheKey !== null) {
                $this->cacheManager->set($cacheKey, $html, $policy['ttl'], $policy['tags']);
            }
        }

        return $html;
    }

    private function enqueueManifestAssets(?PluginManifest $manifest): void
    {
        if ($manifest === null || $this->twig === null || !$this->twig->hasExtension(TwigAssetExtension::class)) {
            return;
        }
        /** @var PageAssetCollector $collector */
        $collector = $this->twig->getExtension(TwigAssetExtension::class)->getCollector();
        $collector->setPluginRegistry($this->pluginRegistry);
        $collector->enqueuePluginManifest($manifest);
    }
}
