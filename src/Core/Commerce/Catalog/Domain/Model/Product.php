<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Catalog\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use DateTimeImmutable;

/**
 * Domain entity representing an e-commerce product in the Shop tier.
 *
 * Enforces business invariants for storefront sale availability, date windows,
 * variant collections, and pricing structures.
 *
 * @package App\Core\Commerce\Catalog\Domain\Model
 */
final class Product
{
    public string $name = '';
    public float $priceGross = 0.0;
    public float $priceNet = 0.0;
    public ?string $fullDescription = null;
    public string $languageCode = '*';
    public ?string $metaTitle = null;
    public ?string $metaDescription = null;
    /**
     * @param int                      $id
     * @param string                   $productName
     * @param string                   $slug
     * @param float                    $salesPriceGross
     * @param float                    $salesPriceNet
     * @param float                    $taxRate
     * @param string                   $currency
     * @param string                   $unit
     * @param bool                     $isForSale
     * @param ?int                     $categoryId
     * @param ?DateTimeImmutable       $saleStartDate
     * @param ?DateTimeImmutable       $saleEndDate
     * @param ?string                  $sku
     * @param ?string                  $barcode
     * @param ?string                  $thumbnailUrl
     * @param list<array<string, mixed>> $images
     * @param ?string                  $shortDescription
     * @param ?string                  $fullDescription
     * @param bool                     $hasVariants
     * @param int                      $stockQuantity
     * @param bool                     $isFeatured
     * @param int                      $specialAccess
     * @param list<ProductVariant>     $variants
     */
    public function __construct(
        public int $id,
        public string $productName,
        public string $slug,
        public float $salesPriceGross,
        public float $salesPriceNet,
        public float $taxRate = 0.00,
        public string $currency = '',
        public string $unit = 'pcs',
        public bool $isForSale = true,
        public ?int $categoryId = null,
        public ?DateTimeImmutable $saleStartDate = null,
        public ?DateTimeImmutable $saleEndDate = null,
        public ?string $sku = null,
        public ?string $barcode = null,
        public ?string $thumbnailUrl = null,
        public array $images = [],
        public ?string $shortDescription = null,
        ?string $fullDescription = null,
        public bool $hasVariants = false,
        public int $stockQuantity = 0,
        public bool $isFeatured = false,
        public int $specialAccess = 1,
        public array $variants = [],
        public ?int $supplierId = null,
        public ?string $supplierName = null,
        public ?string $supplierLogoUrl = null,
        public ?string $supplierSlug = null,
        public ?string $brandName = null,
        public ?string $googleProductCategory = null,
        public string $taxClass = 'standard',
        public bool $isDigitalOrCustom = false,
        public string $parcelSize = 'standard'
    ) {
        $this->name = $this->productName;
        $this->priceGross = $this->salesPriceGross;
        $this->priceNet = $this->salesPriceNet;
        $this->fullDescription = $fullDescription !== null
            ? HtmlSanitizerService::sanitizeRichText($fullDescription)
            : null;
    }

    /**
     * Checks if product is currently eligible and available for online purchase.
     *
     * Invariants:
     * - isForSale must be true
     * - specialAccess must be 1 (active/available)
     * - current date must be >= saleStartDate (if start date is specified)
     * - current date must be <= saleEndDate (if end date is specified)
     *
     * @param DateTimeImmutable|null $now Optional target time reference.
     * @return bool True if product can be added to cart and bought.
     */
    public function isAvailableForSale(?DateTimeImmutable $now = null): bool
    {
        if (!$this->isForSale || $this->specialAccess !== 1) {
            return false;
        }

        $current = $now ?? new DateTimeImmutable();
        $today = $current->setTime(0, 0, 0);

        $tooEarly = $this->saleStartDate !== null && $today < $this->saleStartDate->setTime(0, 0, 0);
        $tooLate = $this->saleEndDate !== null && $today > $this->saleEndDate->setTime(23, 59, 59);

        return !$tooEarly && !$tooLate;
    }

    /**
     * Returns primary display image URL with fallback to default placeholder.
     */
    public function primaryImageUrl(): string
    {
        if ($this->thumbnailUrl !== null && trim($this->thumbnailUrl) !== '') {
            return $this->thumbnailUrl;
        }

        if (!empty($this->images) && is_array($this->images[0] ?? null)) {
            $imgUrl = (string) ($this->images[0]['url'] ?? $this->images[0]['path'] ?? '');
            if ($imgUrl !== '') {
                return $imgUrl;
            }
        }

        return '/assets/images/cms/placeholder-product.webp';
    }

    /**
     * Finds active variant matching specified attribute combination.
     *
     * @param array<string, string> $criteria Key-value attribute map (e.g. ['size' => 'L', 'color' => 'Black']).
     */
    public function findVariant(array $criteria): ?ProductVariant
    {
        foreach ($this->variants as $variant) {
            if (!$variant->isActive) {
                continue;
            }
            if ($variant->matchesAttributes($criteria)) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * Returns a shallow clone with localized `1:M` translation copy overlaid while preserving `1:1` SKU & pricing.
     */
    public function withTranslationOverlay(CatalogEntityTranslation $translation): self
    {
        $clone = clone $this;
        $clone->productName = $translation->name;
        $clone->name = $translation->name;
        $clone->slug = $translation->slug;
        $clone->languageCode = $translation->languageCode;
        if ($translation->unit !== null) {
            $clone->unit = $translation->unit;
        }
        if ($translation->shortDescription !== null) {
            $clone->shortDescription = $translation->shortDescription;
        }
        if ($translation->fullDescription !== null) {
            $clone->fullDescription = $translation->fullDescription;
        }
        $clone->metaTitle = $translation->metaTitle;
        $clone->metaDescription = $translation->metaDescription;

        return $clone;
    }

    /**
     * Resolves manufacturer brand name for Google Shopping and Schema.org from explicit brand or linked supplier.
     */
    public function brand(): string
    {
        $explicit = trim((string) ($this->brandName ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }

        return trim((string) ($this->supplierName ?? ''));
    }

    /**
     * Resolves configured Google Product Taxonomy category string.
     */
    public function googleProductCategory(): string
    {
        return trim((string) ($this->googleProductCategory ?? ''));
    }

    public function availabilitySchema(string $schemaContextUrl = ''): string
    {
        $status = $this->isAvailableForSale() ? 'InStock' : 'OutOfStock';
        $prefix = rtrim(trim($schemaContextUrl), '/');

        return $prefix !== '' ? $prefix . '/' . $status : $status;
    }

    public function conditionSchema(string $schemaContextUrl = ''): string
    {
        $prefix = rtrim(trim($schemaContextUrl), '/');

        return $prefix !== '' ? $prefix . '/NewCondition' : 'NewCondition';
    }

    public function googleAvailability(): string
    {
        return $this->isAvailableForSale()
            ? 'in_stock'
            : 'out_of_stock';
    }

    public function isElectronicDelivery(): bool
    {
        return $this->isDigitalOrCustom || strtolower(trim($this->parcelSize)) === 'electronic';
    }
}
