<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use DateTimeImmutable;

/**
 * Domain entity representing an e-commerce purchasable service in the Shop tier.
 *
 * @package App\Modules\Shop\Catalog\Domain\Model
 */
final class ShopService
{
    public string $name = '';
    public float $priceGross = 0.0;
    public float $priceNet = 0.0;
    public ?string $shortDescription = null;
    public ?string $fullDescription = null;
    public string $languageCode = '*';
    public ?string $metaTitle = null;
    public ?string $metaDescription = null;

    /**
     * @param int                $id
     * @param string             $serviceName
     * @param string             $slug
     * @param float              $salesPriceGross
     * @param float              $salesPriceNet
     * @param float              $taxRate
     * @param string             $currency
     * @param string             $unit
     * @param bool               $isForSale
     * @param ?int               $categoryId
     * @param ?DateTimeImmutable $saleStartDate
     * @param ?DateTimeImmutable $saleEndDate
     * @param ?string            $sku
     * @param ?string            $thumbnailUrl
     * @param ?string            $shortDescription
     * @param ?string            $fullDescription
     * @param int                $specialAccess
     * @param ?int               $crmServiceId
     */
    public function __construct(
        public int $id,
        public string $serviceName,
        public string $slug,
        public float $salesPriceGross,
        public float $salesPriceNet,
        public float $taxRate = 0.00,
        public string $currency = 'EUR',
        public string $unit = 'h',
        public bool $isForSale = true,
        public ?int $categoryId = null,
        public ?DateTimeImmutable $saleStartDate = null,
        public ?DateTimeImmutable $saleEndDate = null,
        public ?string $sku = null,
        public ?string $thumbnailUrl = null,
        ?string $shortDescription = null,
        ?string $fullDescription = null,
        public int $specialAccess = 1,
        public ?int $crmServiceId = null,
        public ?int $supplierId = null,
        public ?string $supplierName = null,
        public ?string $supplierLogoUrl = null,
        public ?string $supplierSlug = null,
        public ?string $brandName = null,
        public ?string $googleProductCategory = null,
        public string $taxClass = 'standard'
    ) {
        $this->shortDescription = $shortDescription;
        $this->fullDescription = $fullDescription !== null
            ? HtmlSanitizerService::sanitizeRichText($fullDescription)
            : null;
        $this->name = $this->serviceName;
        $this->priceGross = $this->salesPriceGross;
        $this->priceNet = $this->salesPriceNet;
    }

    /**
     * Checks if service is currently available for online booking or purchase.
     */
    public function isAvailableForSale(?DateTimeImmutable $now = null): bool
    {
        if (!$this->isForSale || $this->specialAccess !== 1) {
            return false;
        }

        $current = $now ?? new DateTimeImmutable();
        $tooEarly = $this->saleStartDate !== null && $current < $this->saleStartDate->setTime(0, 0, 0);
        $tooLate = $this->saleEndDate !== null && $current > $this->saleEndDate->setTime(23, 59, 59);

        return !$tooEarly && !$tooLate;
    }

    public function brand(): string
    {
        $explicit = trim((string) ($this->brandName ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }

        return trim((string) ($this->supplierName ?? ''));
    }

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

    public function googleAvailability(): string
    {
        return $this->isAvailableForSale() ? 'in_stock' : 'out_of_stock';
    }

    /**
     * Returns a shallow clone with localized `1:M` translation copy overlaid while preserving `1:1` SKU & pricing.
     */
    public function withTranslationOverlay(CatalogEntityTranslation $translation): self
    {
        $clone = clone $this;
        $clone->serviceName = $translation->name;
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
}
