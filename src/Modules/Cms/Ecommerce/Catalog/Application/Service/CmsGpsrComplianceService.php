<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository\SqlCmsPdpAndComparisonRepository;
use PDO;

/**
 * Resolves GPSR (EU Regulation 2023/988) manufacturer identity, EU Responsible Person,
 * safety warnings, CE certificate URL, and extended product compliance metadata.
 */
final readonly class CmsGpsrComplianceService
{
    private SqlCmsPdpAndComparisonRepository $repository;

    public function __construct(
        PDO $pdo,
        private ?CmsConfigService $configService = null,
        ?SqlCmsPdpAndComparisonRepository $repository = null
    ) {
        $this->repository = $repository ?? new SqlCmsPdpAndComparisonRepository($pdo);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveProductCompliance(Product $product): array
    {
        $prodMeta = $this->repository->fetchProductGpsrExtendedRow($product->id);
        $supMeta = $product->supplierId !== null
            ? $this->repository->fetchSupplierGpsrRow($product->supplierId)
            : [];

        $seller = $this->configService?->toSellerPdfArray() ?? [];
        $fallbackAddress = trim(sprintf(
            '%s, %s %s',
            (string) ($seller['street'] ?? ''),
            (string) ($seller['postal_code'] ?? ''),
            (string) ($seller['city'] ?? '')
        ), ', ');

        $sellerCountry = strtoupper(trim((string) (
            $seller['country'] ?? ($this->configService?->defaultCountry() ?? '')
        )));
        $manufacturerName = trim((string) ($supMeta['name'] ?? $product->supplierName ?? ($seller['name'] ?? '')));
        $postalAddress = trim((string) ($supMeta['postal_address'] ?? '')) ?: $fallbackAddress;
        $countryCode = strtoupper(trim((string) ($supMeta['country_code'] ?? $sellerCountry)));
        $contactEmail = trim((string) ($supMeta['email'] ?? ($seller['email'] ?? '')));
        $website = $this->sanitizeUrl((string) ($supMeta['website'] ?? ''));

        $euRespName = trim((string) ($supMeta['eu_responsible_name'] ?? ''));
        $euRespAddr = trim((string) ($supMeta['eu_responsible_address'] ?? ''));
        $euRespEmail = trim((string) ($supMeta['eu_responsible_email'] ?? ''));

        $prodWarnings = trim((string) ($prodMeta['gpsr_safety_warnings'] ?? ''));
        $supSafety = trim((string) ($supMeta['safety_info'] ?? ''));
        $safetyWarnings = $prodWarnings !== '' ? $prodWarnings : $supSafety;
        $ceUrl = $this->sanitizeUrl((string) ($prodMeta['ce_certificate_url'] ?? ''));

        $regularGross = isset($prodMeta['regular_price_gross']) && (float) $prodMeta['regular_price_gross'] > 0.0
            ? (float) $prodMeta['regular_price_gross']
            : null;
        $unitFactor = isset($prodMeta['unit_price_factor']) && (float) $prodMeta['unit_price_factor'] > 0.0
            ? (float) $prodMeta['unit_price_factor']
            : null;
        $unitBase = trim((string) ($prodMeta['unit_price_base'] ?? ''));

        return [
            'manufacturer_name'      => $manufacturerName !== '' ? $manufacturerName : $product->brand(),
            'postal_address'         => $postalAddress,
            'country_code'           => $countryCode,
            'contact_email'          => $contactEmail,
            'website'                => $website,
            'eu_responsible_name'    => $euRespName,
            'eu_responsible_address' => $euRespAddr,
            'eu_responsible_email'   => $euRespEmail,
            'safety_warnings'        => $safetyWarnings,
            'ce_certificate_url'     => $ceUrl,
            'regular_price_gross'    => $regularGross,
            'unit_price_factor'      => $unitFactor,
            'unit_price_base'        => $unitBase !== '' ? $unitBase : $product->unit,
            'is_digital_or_custom'   => !empty($prodMeta['is_digital_or_custom']),
        ];
    }

    private function sanitizeUrl(string $rawUrl): string
    {
        $clean = trim($rawUrl);
        if ($clean === '') {
            return '';
        }

        return (str_starts_with($clean, '/') && !str_starts_with($clean, '//'))
            || str_starts_with($clean, 'https://')
            ? $clean
            : '';
    }
}
