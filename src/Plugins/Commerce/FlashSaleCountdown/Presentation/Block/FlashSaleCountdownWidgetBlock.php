<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\FlashSaleCountdown\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Domain\Model\Product;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use DateTimeImmutable;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Flash Sale Countdown Page Plugin (`flash_sale_countdown`) with live JS countdown ticker
 * driven by product `saleStartDate`/`saleEndDate` or explicit `deadline`/`countdown_until`.
 */
final readonly class FlashSaleCountdownWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'banner', 'compact'];

    public function __construct(
        private ?CmsCatalogService $catalogService = null,
        private TierVisibilityAccessPolicy $viewAccessPolicy = new TierVisibilityAccessPolicy(),
        ?TwigEnvironment $twig = null,
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $now = isset($options['now']) && $options['now'] instanceof DateTimeImmutable
            ? $options['now']
            : new DateTimeImmutable();

        $limit = max(1, min(8, (int) ($options['limit'] ?? 4)));
        $saleProducts = $this->resolveSaleProducts($options, $now, $limit);
        $deadline = $this->resolveDeadline($options, $saleProducts, $now);
        if ($deadline === '') {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $locale = CmsBlockSupport::locale($options);
        $base = CmsBlockSupport::shopBase($options);
        $eyebrow = trim((string) ($options['eyebrow'] ?? CmsBlockSupport::t(
            $this->translator,
            'flash_sale_eyebrow',
            'Limited-time offer',
            [],
            $locale,
        )));
        $title = trim((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'flash_sale_title',
            'Flash sale',
            [],
            $locale,
        )));
        $subtitle = trim((string) ($options['subtitle'] ?? ''));
        $ctaLabel = trim((string) ($options['cta_label'] ?? CmsBlockSupport::t(
            $this->translator,
            'flash_sale_cta',
            'Shop offer',
            [],
            $locale,
        )));
        $ctaUrl = SafeCmsUrlFilter::sanitize(
            trim((string) ($options['cta_url'] ?? ($base . '/products'))),
            $base . '/products',
        );

        $productLinks = [];
        foreach ($saleProducts as $p) {
            $productLinks[] = [
                'name' => $p->productName,
                'href' => $base . '/p/' . rawurlencode($p->slug),
            ];
        }

        return $this->renderPluginTemplate(
            'flash_sale_countdown',
            [
                'variant'       => $variant,
                'eyebrow'       => $eyebrow,
                'title'         => $title,
                'subtitle'      => $subtitle,
                'deadline'      => $deadline,
                'cta_label'     => $ctaLabel,
                'cta_url'       => $ctaUrl,
                'products'      => $saleProducts,
                'product_links' => $productLinks,
                'shop_base'     => $base,
            ],
            'cms/plugins/flash_sale_countdown.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return list<Product>
     */
    private function resolveSaleProducts(array $options, DateTimeImmutable $now, int $limit): array
    {
        $pool = $this->collectCandidateProducts($options, $limit);
        $active = array_values(array_filter(
            $pool,
            fn(Product $p): bool => $this->isInSaleWindow($p, $now),
        ));

        return array_slice($active, 0, $limit);
    }

    /**
     * @param array<string, mixed> $options
     * @return list<Product>
     */
    private function collectCandidateProducts(array $options, int $limit): array
    {
        if (isset($options['products']) && is_array($options['products'])) {
            $supplied = array_values(array_filter(
                $options['products'],
                static fn(mixed $p): bool => $p instanceof Product,
            ));

            return $this->catalogService === null
                ? $supplied
                : $this->catalogService->filterProductsByCategoryAccess(
                    $supplied,
                    $this->catalogService->getAllCategories(),
                    $this->viewAccessPolicy,
                    CmsBlockSupport::visitorContext($options),
                );
        }
        if ($this->catalogService === null) {
            return [];
        }

        return $this->catalogService->filterProductsByCategoryAccess(
            $this->catalogService->getFeaturedProducts($limit * 2),
            $this->catalogService->getAllCategories(),
            $this->viewAccessPolicy,
            CmsBlockSupport::visitorContext($options),
        );
    }

    private function isInSaleWindow(Product $product, DateTimeImmutable $now): bool
    {
        if ($product->saleEndDate === null || $now > $product->saleEndDate) {
            return false;
        }

        return $product->saleStartDate === null || $now >= $product->saleStartDate;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<Product>        $saleProducts
     */
    private function resolveDeadline(array $options, array $saleProducts, DateTimeImmutable $now): string
    {
        $explicit = CmsBlockSupport::sanitizeCountdownDate(
            (string) ($options['deadline'] ?? $options['countdown_until'] ?? ''),
        );
        if ($explicit !== '') {
            $ts = strtotime($explicit);
            if ($ts !== false && $ts > $now->getTimestamp()) {
                return $explicit;
            }

            return '';
        }

        $earliest = null;
        foreach ($saleProducts as $p) {
            if ($p->saleEndDate !== null && ($earliest === null || $p->saleEndDate < $earliest)) {
                $earliest = $p->saleEndDate;
            }
        }

        return $earliest !== null ? $earliest->format('Y-m-d\TH:i:s\Z') : '';
    }
}
