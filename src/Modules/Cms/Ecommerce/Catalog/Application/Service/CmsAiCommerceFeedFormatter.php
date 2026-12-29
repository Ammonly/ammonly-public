<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Seo\Application\Service\SitemapAndRobotsBuilder;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Start\Pages\Domain\Model\CmsPage;
use XMLWriter;

/**
 * Formats Ceneo XML (`XMLWriter`), Agentic Commerce `llms.txt`, Product Markdown cards (`/cms/p/{slug}.md`),
 * and AI Shopping NDJSON feeds (`/cms/feeds/ai-products.jsonl`) using simple boolean availability.
 */
final readonly class CmsAiCommerceFeedFormatter
{
    /**
     * @param list<Product>  $products
     * @param list<Category> $categories
     */
    public function formatCeneoXml(array $products, array $categories, string $baseUrl, string $prefix): string
    {
        $catMap = [];
        foreach ($categories as $cat) {
            $catMap[$cat->id] = $cat->categoryName ?: $cat->name;
        }

        $w = new XMLWriter();
        $w->openMemory();
        $w->startDocument('1.0', 'UTF-8');
        $w->setIndent(true);
        $w->startElement('offers');
        $w->writeAttribute('version', '1');

        foreach ($products as $prod) {
            $img = $this->resolveAbsUrl($prod->primaryImageUrl(), $baseUrl);
            $catName = $catMap[$prod->categoryId ?? 0] ?? 'General';
            $baseMpn = $prod->sku ?: $prod->slug;
            $prodUrl = "{$baseUrl}{$prefix}/p/" . rawurlencode($prod->slug);
            $this->writeCeneoOffer($w, [
                'id'    => (string) $prod->id,
                'url'   => $prodUrl,
                'price' => $prod->salesPriceGross,
                'avail' => $prod->isAvailableForSale(),
                'cat'   => $catName,
                'title' => $prod->productName,
                'img'   => $img,
                'brand' => $prod->brand(),
                'mpn'   => $baseMpn,
                'ean'   => $prod->barcode,
            ]);
            $this->writeCeneoProductVariants($w, $prod, $prodUrl, $catName, $img, $baseMpn, $baseUrl);
        }

        $w->endElement();
        $w->endDocument();

        return $w->outputMemory();
    }

    /**
     * @param list<Product>      $products
     * @param list<Category>     $categories
     * @param list<CmsPage>     $pages
     * @param array{
     *     canonical_pages?: array<int, string>,
     *     canonical_categories?: array<int, string>,
     *     description?: string
     * } $seoContext
     */
    public function formatLlmsTxt(
        array $products,
        array $categories,
        array $pages,
        string $baseUrl,
        string $prefix,
        string $storeName = 'Ammonly Store',
        array $seoContext = [],
    ): string {
        $siteDescription = trim((string) ($seoContext['description'] ?? ''));
        $summary = $siteDescription !== ''
            ? $siteDescription
            : 'Structured B2C & B2B Commerce Catalog and Knowledge Base for AI Assistants & Search Agents.';
        $lines = [
            '# ' . $storeName,
            '',
            '> ' . $summary,
            '',
            '## Machine-Readable Feeds',
            "- [AI Products JSONL]({$baseUrl}{$prefix}/feeds/ai-products.jsonl)",
            "- [Google Merchant XML]({$baseUrl}{$prefix}/feed.xml)",
            "- [Ceneo Offers XML]({$baseUrl}{$prefix}/feeds/ceneo.xml)",
            "- [XML Sitemap]({$baseUrl}{$prefix}/sitemap.xml)",
        ];
        $this->appendLlmsCategoriesSection(
            $lines,
            $categories,
            $seoContext['canonical_categories'] ?? [],
            $baseUrl,
            $prefix
        );
        $this->appendLlmsProductsSection($lines, $products, $baseUrl, $prefix);
        $this->appendLlmsPagesSection($lines, $pages, $seoContext['canonical_pages'] ?? [], $baseUrl, $prefix);

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string>       $lines
     * @param list<Category>     $categories
     * @param array<int, string> $canonicalCategoryUrls
     */
    private function appendLlmsCategoriesSection(
        array &$lines,
        array $categories,
        array $canonicalCategoryUrls,
        string $baseUrl,
        string $prefix,
    ): void {
        $indexable = array_values(array_filter(
            $categories,
            static fn(Category $cat): bool => !SitemapAndRobotsBuilder::isNoindexDirective($cat->metaRobots)
        ));
        if ($indexable === []) {
            return;
        }
        $lines[] = '';
        $lines[] = '## Categories';
        foreach ($indexable as $cat) {
            $catLabel = $cat->categoryName ?: $cat->name;
            $catPath = $canonicalCategoryUrls[$cat->id] ?? ("{$prefix}/category/" . rawurlencode($cat->slug));
            $lines[] = "- [{$catLabel}](" . $this->resolveAbsUrl($catPath, $baseUrl) . ')';
        }
    }

    /**
     * @param list<string>  $lines
     * @param list<Product> $products
     */
    private function appendLlmsProductsSection(array &$lines, array $products, string $baseUrl, string $prefix): void
    {
        if ($products === []) {
            return;
        }
        $lines[] = '';
        $lines[] = '## Featured Products (Markdown Spec Cards)';
        foreach (array_slice($products, 0, 50) as $prod) {
            $avail = $prod->isAvailableForSale() ? 'Available' : 'Unavailable';
            $price = number_format($prod->salesPriceGross, 2, '.', '') . ' ' . $prod->currency;
            $lines[] = "- [{$prod->productName}]({$baseUrl}{$prefix}/p/" . rawurlencode($prod->slug)
                . ".md) - {$price} ({$avail})";
        }
    }

    /**
     * @param list<string>       $lines
     * @param list<CmsPage>     $pages
     * @param array<int, string> $canonicalPageUrls
     */
    private function appendLlmsPagesSection(
        array &$lines,
        array $pages,
        array $canonicalPageUrls,
        string $baseUrl,
        string $prefix,
    ): void {
        $indexablePages = array_values(array_filter(
            $pages,
            static fn(CmsPage $pg): bool => !SitemapAndRobotsBuilder::isNoindexDirective($pg->metaRobots)
        ));
        if ($indexablePages === []) {
            return;
        }
        $lines[] = '';
        $lines[] = '## Knowledge Base & Documentation';
        foreach ($indexablePages as $pg) {
            $pgPath = $canonicalPageUrls[$pg->id] ?? ("{$prefix}/page/" . rawurlencode($pg->slug));
            $lines[] = "- [{$pg->title}](" . $this->resolveAbsUrl($pgPath, $baseUrl) . ')';
        }
    }

    public function formatProductMarkdown(Product $prod, string $baseUrl, string $prefix): string
    {
        $buyUrl = "{$baseUrl}{$prefix}/p/" . rawurlencode($prod->slug);
        $avail = $prod->isAvailableForSale() ? 'Available' : 'Unavailable';
        $lines = [
            '# ' . $prod->productName,
            '',
            '- **SKU**: `' . ($prod->sku ?: ('PROD-' . $prod->id)) . '`',
            '- **Availability**: ' . $avail,
            '- **Price (Gross)**: ' . number_format($prod->salesPriceGross, 2, '.', '') . ' ' . $prod->currency,
            '- **Price (Net)**: ' . number_format($prod->salesPriceNet, 2, '.', '') . ' ' . $prod->currency,
            '- **Canonical URL**: ' . $buyUrl,
        ];
        if ($prod->barcode !== null && $prod->barcode !== '') {
            $lines[] = '- **EAN / GTIN**: `' . $prod->barcode . '`';
        }
        $summary = trim(strip_tags($prod->shortDescription ?: ($prod->fullDescription ?? '')));
        if ($summary !== '') {
            $lines[] = '';
            $lines[] = '## Summary';
            $lines[] = $summary;
        }
        $activeVariants = array_values(array_filter(
            $prod->variants,
            static fn($v): bool => $v->isActive
        ));
        if ($activeVariants !== []) {
            $lines[] = '';
            $lines[] = '## Variants';
            foreach ($activeVariants as $v) {
                $vPrice = number_format($v->priceOverrideGross ?? $prod->salesPriceGross, 2, '.', '');
                $vSku = $v->variantSku !== '' ? $v->variantSku : ('VAR-' . $v->id);
                $lines[] = '- ' . $v->variantName . ' (`' . $vSku . '`) - ' . $vPrice . ' ' . $prod->currency;
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /** @param list<Product> $products */
    public function formatAiProductsJsonl(array $products, string $baseUrl, string $prefix): string
    {
        $lines = [];
        foreach ($products as $prod) {
            $row = [
                'id'           => $prod->sku ?: (string) $prod->id,
                'title'        => $prod->productName,
                'url'          => "{$baseUrl}{$prefix}/p/" . rawurlencode($prod->slug),
                'markdown_url' => "{$baseUrl}{$prefix}/p/" . rawurlencode($prod->slug) . '.md',
                'price_gross'  => round($prod->salesPriceGross, 2),
                'price_net'    => round($prod->salesPriceNet, 2),
                'currency'     => $prod->currency,
                'available'    => $prod->isAvailableForSale(),
                'brand'        => $prod->brand(),
                'gtin'         => $prod->barcode,
            ];
            $lines[] = (string) json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            foreach ($prod->variants as $v) {
                if (!$v->isActive) {
                    continue;
                }
                $vGross = round($v->priceOverrideGross ?? $prod->salesPriceGross, 2);
                $vNet = round($v->priceOverrideNet ?? $prod->salesPriceNet, 2);
                $lines[] = (string) json_encode([
                    'id'           => $v->variantSku !== '' ? $v->variantSku : ($prod->id . '-v' . $v->id),
                    'parent_id'    => $row['id'],
                    'title'        => $prod->productName . ' - ' . $v->variantName,
                    'url'          => $row['url'] . '?variant=' . $v->id,
                    'markdown_url' => $row['markdown_url'],
                    'price_gross'  => $vGross,
                    'price_net'    => $vNet,
                    'currency'     => $prod->currency,
                    'available'    => $prod->isAvailableForSale(),
                    'brand'        => $prod->brand(),
                    'gtin'         => $v->barcode ?? $prod->barcode,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        return implode("\n", $lines) . ($lines !== [] ? "\n" : '');
    }

    private function resolveAbsUrl(string $rawUrl, string $baseUrl): string
    {
        return str_starts_with($rawUrl, 'http') ? $rawUrl : "{$baseUrl}{$rawUrl}";
    }

    private function writeCeneoProductVariants(
        XMLWriter $w,
        Product $prod,
        string $prodUrl,
        string $catName,
        string $fallbackImg,
        string $baseMpn,
        string $baseUrl
    ): void {
        foreach ($prod->variants as $v) {
            if (!$v->isActive) {
                continue;
            }
            $vRawImg = ($v->thumbnailUrl !== null && $v->thumbnailUrl !== '') ? $v->thumbnailUrl : '';
            $vImg = $vRawImg !== '' ? $this->resolveAbsUrl($vRawImg, $baseUrl) : $fallbackImg;
            $this->writeCeneoOffer($w, [
                'id'    => $prod->id . '-v' . $v->id,
                'url'   => $prodUrl . '?variant=' . $v->id,
                'price' => $v->priceOverrideGross ?? $prod->salesPriceGross,
                'avail' => $prod->isAvailableForSale(),
                'cat'   => $catName,
                'title' => $prod->productName . ' - ' . $v->variantName,
                'img'   => $vImg,
                'brand' => $prod->brand(),
                'mpn'   => $v->variantSku !== '' ? $v->variantSku : $baseMpn,
                'ean'   => $v->barcode ?? $prod->barcode,
            ]);
        }
    }

    /** @param array<string, mixed> $offer */
    private function writeCeneoOffer(XMLWriter $w, array $offer): void
    {
        $w->startElement('o');
        $w->writeAttribute('id', (string) $offer['id']);
        $w->writeAttribute('url', (string) $offer['url']);
        $w->writeAttribute('price', number_format((float) $offer['price'], 2, '.', ''));
        $w->writeAttribute('avail', !empty($offer['avail']) ? '1' : '99');
        $w->writeAttribute('set', '0');
        $w->startElement('cat');
        $w->writeCdata(self::escapeCdata((string) $offer['cat']));
        $w->endElement();
        $w->startElement('name');
        $w->writeCdata(self::escapeCdata((string) $offer['title']));
        $w->endElement();
        $w->startElement('imgs');
        $w->startElement('main');
        $w->writeAttribute('url', (string) $offer['img']);
        $w->endElement();
        $w->endElement();
        $w->startElement('attrs');
        $this->writeCeneoAttr($w, 'Producent', (string) $offer['brand']);
        $this->writeCeneoAttr($w, 'Kod_producenta', (string) $offer['mpn']);
        $ean = isset($offer['ean']) ? trim((string) $offer['ean']) : '';
        if ($ean !== '') {
            $this->writeCeneoAttr($w, 'EAN', $ean);
        }
        $w->endElement();
        $w->endElement();
    }

    private function writeCeneoAttr(XMLWriter $w, string $name, string $value): void
    {
        $w->startElement('a');
        $w->writeAttribute('name', $name);
        $w->writeCdata(self::escapeCdata($value));
        $w->endElement();
    }

    private static function escapeCdata(string $value): string
    {
        return str_replace(']]>', ']]]]><![CDATA[>', $value);
    }
}
