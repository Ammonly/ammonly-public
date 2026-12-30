<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Commerce\Catalog\Application\DTO\CmsOmnibusPriceDto;
use App\Core\Commerce\Catalog\Domain\Model\Product;
use App\Core\Commerce\Catalog\Domain\Model\ProductVariant;

/**
 * Prepares normalized PDP gallery media (images + optional video slides), per-axis variant
 * selector specifications (color/image swatches + spec pills), and variant matrix payloads.
 */
final readonly class CmsPdpMediaAndVariantPresenter
{
    public const int LOW_STOCK_THRESHOLD = 5;

    /** @var list<string> */
    private const array COLOR_AXIS_KEYWORDS = [
        'color', 'colour', 'kolor', 'farbe', 'finish', 'shade', 'hue',
    ];

    /** @var array<string, string> */
    private const array COLOR_SWATCH_MAP = [
        'black' => '#111827', 'white' => '#f8fafc', 'silver' => '#cbd5e1',
        'gray' => '#64748b', 'grey' => '#64748b', 'graphite' => '#334155', 'anthracite' => '#1e293b',
        'blue' => '#2563eb', 'navy' => '#1e3a8a', 'red' => '#dc2626', 'green' => '#16a34a',
        'yellow' => '#eab308', 'orange' => '#ea580c', 'brown' => '#78350f',
        'beige' => '#d6cbb8', 'gold' => '#ca8a04',
    ];

    public function __construct(
        private ?CmsOmnibusPriceService $omnibusService = null
    ) {
    }

    /**
     * Normalizes product images and optional video slides into a deduplicated gallery list.
     *
     * @return list<array{
     *     url: string,
     *     thumb_url: string,
     *     alt: string,
     *     type: string,
     *     poster_url: string,
     *     width: int,
     *     height: int
     * }>
     */
    public function buildGalleryMedia(Product $product): array
    {
        $items = [];
        $seen = [];
        $primary = $this->sanitizeMediaUrl($product->primaryImageUrl());

        foreach ($product->images as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $normalized = $this->normalizeGalleryEntry($entry, $product->productName, $idx + 1, $primary);
            if ($normalized !== null && !isset($seen[$normalized['url']])) {
                $seen[$normalized['url']] = true;
                $items[] = $normalized;
            }
        }

        if ($primary !== '' && !isset($seen[$primary])) {
            array_unshift($items, [
                'url'        => $primary,
                'thumb_url'  => $primary,
                'alt'        => $product->productName,
                'type'       => 'image',
                'poster_url' => $primary,
                'width'      => 800,
                'height'     => 800,
            ]);
        }

        return $items;
    }

    /**
     * Builds the client-side variant matrix payload for live SKU/price/Omnibus/image/stock swaps.
     *
     * @return list<array<string, mixed>>
     */
    public function buildVariantMatrix(
        Product $product,
        ?float $regularGross,
        ?CmsOmnibusPriceDto $baseOmnibus
    ): array {
        $matrix = [];
        foreach ($product->variants as $variant) {
            $gross = $variant->priceOverrideGross ?? $product->salesPriceGross;
            $net = $this->resolveVariantNetPrice($product, $variant, $gross);
            $hasDiscount = $regularGross !== null && $regularGross > $gross && $regularGross > 0.0;
            $omnibusGross = $this->resolveVariantOmnibusGross($product, $variant, $gross, $regularGross, $baseOmnibus);
            $avail = $product->isAvailableForSale() && $variant->isActive && $variant->isInStock();

            $matrix[] = [
                'id'             => $variant->id,
                'sku'            => $variant->variantSku,
                'name'           => $variant->variantName,
                'attributes'     => $variant->attributes,
                'price_gross'    => round($gross, 2),
                'price_net'      => round($net, 2),
                'regular_gross'  => $hasDiscount ? round($regularGross, 2) : null,
                'discount_pct'   => $hasDiscount ? (int) round((($regularGross - $gross) / $regularGross) * 100) : null,
                'omnibus_gross'  => $omnibusGross,
                'available'      => $avail,
                'stock_quantity' => $variant->stockQuantity,
                'low_stock'      => $avail && $variant->stockQuantity > 0
                    && $variant->stockQuantity <= self::LOW_STOCK_THRESHOLD,
                'thumbnail_url'  => $this->sanitizeMediaUrl((string) ($variant->thumbnailUrl ?? '')),
            ];
        }

        return $matrix;
    }

    /**
     * Builds structured per-axis specifications for color/image swatches and size/spec chips.
     *
     * @param array<string, list<string>> $variantAxes
     * @param list<array<string, mixed>>  $productAttributes
     * @return list<array{
     *     name: string,
     *     label: string,
     *     is_color: bool,
     *     options: list<array{value: string, swatch_color: ?string, swatch_image: ?string}>
     * }>
     */
    public function buildVariantAxisSpecs(Product $product, array $variantAxes, array $productAttributes = []): array
    {
        $labelByCode = [];
        foreach ($productAttributes as $attr) {
            $code = strtolower(trim((string) ($attr['code'] ?? $attr['attribute_code'] ?? '')));
            $name = trim((string) ($attr['name'] ?? $attr['attribute_name'] ?? $attr['label'] ?? ''));
            if ($code !== '' && $name !== '') {
                $labelByCode[$code] = $name;
            }
        }
        $specs = [];
        foreach ($variantAxes as $axisName => $values) {
            $isColor = $this->isColorAxis($axisName);
            $options = [];
            foreach ($values as $optVal) {
                $options[] = [
                    'value'        => $optVal,
                    'swatch_color' => $isColor ? $this->resolveSwatchColor($optVal) : null,
                    'swatch_image' => $isColor ? $this->findAxisOptionImage($product, $axisName, $optVal) : null,
                ];
            }
            $normKey = strtolower(trim($axisName));
            $fallbackLabel = str_contains($axisName, '_')
                ? ucfirst(str_replace('_', ' ', $axisName))
                : $axisName;
            $specs[] = [
                'name'     => $axisName,
                'label'    => $labelByCode[$normKey] ?? $fallbackLabel,
                'is_color' => $isColor,
                'options'  => $options,
            ];
        }

        return $specs;
    }

    /**
     * Extracts multi-axis variant values when merchandising service is absent.
     *
     * @return array<string, list<string>>
     */
    public function extractAxesFromVariants(Product $product): array
    {
        $axes = [];
        foreach ($product->variants as $variant) {
            foreach ($variant->attributes as $axis => $val) {
                $axisName = trim((string) $axis);
                $optVal = trim((string) $val);
                if ($axisName !== '' && $optVal !== '' && !in_array($optVal, $axes[$axisName] ?? [], true)) {
                    $axes[$axisName][] = $optVal;
                }
            }
        }

        return $axes;
    }

    public function resolveActiveVariant(Product $product, ?int $selectedVarId): ?ProductVariant
    {
        if (!$product->hasVariants || $product->variants === []) {
            return null;
        }
        $firstAvailable = null;
        foreach ($product->variants as $variant) {
            if ($selectedVarId !== null && $variant->id === $selectedVarId) {
                return $variant;
            }
            if ($firstAvailable === null && $variant->isActive && $variant->isInStock()) {
                $firstAvailable = $variant;
            }
        }

        return $firstAvailable ?? $product->variants[0];
    }

    public function resolveLowStockCount(Product $product, ?ProductVariant $activeVariant): ?int
    {
        if (!$product->isAvailableForSale()) {
            return null;
        }
        if ($activeVariant !== null) {
            $qty = $activeVariant->isInStock() ? $activeVariant->stockQuantity : 0;
        } else {
            $qty = $product->stockQuantity;
        }

        return ($qty > 0 && $qty <= self::LOW_STOCK_THRESHOLD) ? $qty : null;
    }

    public function resolveVariantNetPrice(Product $product, ?ProductVariant $variant, float $gross): float
    {
        if ($variant !== null && $variant->priceOverrideNet !== null) {
            return $variant->priceOverrideNet;
        }
        if ($variant === null || $variant->priceOverrideGross === null) {
            return $product->salesPriceNet;
        }
        $divisor = 1.0 + ($product->taxRate / 100.0);

        return $divisor > 0.0 ? round($gross / $divisor, 2) : $gross;
    }

    /**
     * @param array<string, mixed> $entry
     * @return ?array{
     *     url: string,
     *     thumb_url: string,
     *     alt: string,
     *     type: string,
     *     poster_url: string,
     *     width: int,
     *     height: int
     * }
     */
    private function normalizeGalleryEntry(array $entry, string $productName, int $pos, string $fallbackPoster): ?array
    {
        $rawUrl = (string) ($entry['video_url'] ?? $entry['url'] ?? $entry['path'] ?? '');
        $url = $this->sanitizeMediaUrl($rawUrl);
        if ($url === '') {
            return null;
        }
        $lower = strtolower((string) parse_url($url, PHP_URL_PATH));
        $isVideo = ($entry['type'] ?? '') === 'video'
            || isset($entry['video_url'])
            || str_ends_with($lower, '.mp4')
            || str_ends_with($lower, '.webm');
        $defaultThumb = $isVideo ? $fallbackPoster : $url;
        $rawThumb = (string) ($entry['thumb_url'] ?? $entry['poster_url'] ?? $defaultThumb);
        $thumb = $this->sanitizeMediaUrl($rawThumb);
        if ($thumb === '') {
            $thumb = $defaultThumb;
        }
        $alt = trim((string) ($entry['alt'] ?? '')) ?: sprintf('%s - %d', $productName, $pos);

        return [
            'url'        => $url,
            'thumb_url'  => $thumb,
            'alt'        => $alt,
            'type'       => $isVideo ? 'video' : 'image',
            'poster_url' => $thumb,
            'width'      => max(1, (int) ($entry['width'] ?? 800)),
            'height'     => max(1, (int) ($entry['height'] ?? 800)),
        ];
    }

    private function resolveVariantOmnibusGross(
        Product $product,
        ProductVariant $variant,
        float $gross,
        ?float $regularGross,
        ?CmsOmnibusPriceDto $baseOmnibus
    ): ?float {
        if ($variant->priceOverrideGross !== null && $this->omnibusService !== null) {
            $dto = $this->omnibusService->resolveOmnibusPrice(
                $product->id,
                $variant->id,
                $gross,
                $regularGross,
                $product->currency
            );

            return $dto->isDiscounted ? round($dto->lowestPrice30DaysGross, 2) : null;
        }

        return ($baseOmnibus !== null && $baseOmnibus->isDiscounted)
            ? round($baseOmnibus->lowestPrice30DaysGross, 2)
            : null;
    }

    private function isColorAxis(string $axisName): bool
    {
        $lower = mb_strtolower(trim($axisName));
        foreach (self::COLOR_AXIS_KEYWORDS as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }

        return false;
    }

    private function resolveSwatchColor(string $value): ?string
    {
        $trimmed = trim($value);
        if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $trimmed) === 1) {
            return strtolower($trimmed);
        }
        $lower = mb_strtolower($trimmed);
        $resolved = self::COLOR_SWATCH_MAP[$lower] ?? null;
        if ($resolved === null) {
            foreach (self::COLOR_SWATCH_MAP as $name => $hex) {
                if (str_contains($lower, $name)) {
                    $resolved = $hex;
                    break;
                }
            }
        }

        return $resolved;
    }

    private function findAxisOptionImage(Product $product, string $axisName, string $optVal): ?string
    {
        foreach ($product->variants as $variant) {
            if ($variant->matchesAttributes([$axisName => $optVal])) {
                $url = $this->sanitizeMediaUrl((string) ($variant->thumbnailUrl ?? ''));
                if ($url !== '') {
                    return $url;
                }
            }
        }

        return null;
    }

    private function sanitizeMediaUrl(string $rawUrl): string
    {
        $url = trim($rawUrl);
        if ($url === '') {
            return '';
        }
        $isSafeRelative = str_starts_with($url, '/') && !str_starts_with($url, '//') && !str_starts_with($url, '/\\');
        $isSafeHttp = str_starts_with($url, 'https://') || str_starts_with($url, 'http://');

        return ($isSafeRelative || $isSafeHttp) ? $url : '';
    }
}
