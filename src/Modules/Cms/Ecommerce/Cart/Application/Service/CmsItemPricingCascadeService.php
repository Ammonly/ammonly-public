<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Cart\Domain\Exception\CmsCartException;
use App\Modules\Cms\Ecommerce\Cart\Infrastructure\Repository\SqlCmsB2bCommercialRepository;
use App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository\SqlCmsPdpAndComparisonRepository;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Unified Storefront Item Pricing Cascade & CPQ Schema Validator:
 * 1. Preserves locked unit prices (`attributesSnapshot['price_locked'] === '1'`) from `#66 Quotes` / Shared Carts.
 * 2. Evaluates quantity-based volume price breaks (`s_mod_product_price_tiers_records`).
 * 3. Evaluates B2B company/category contract prices (`s_mod_b2b_contract_prices_records`) and picks the lowest price.
 * 4. Validates required CPQ customization fields against `s_mod_products_records.cpq_schema_json`.
 *
 * @package App\Modules\Cms\Ecommerce\Cart\Application\Service
 */
final readonly class CmsItemPricingCascadeService
{
    private SqlCmsPdpAndComparisonRepository $pdpRepo;
    private SqlCmsB2bCommercialRepository $b2bRepo;
    private CmsB2bCorporatePolicyService $b2bPolicy;

    public function __construct(
        PDO $pdo,
        ?SqlCmsPdpAndComparisonRepository $pdpRepo = null,
        ?SqlCmsB2bCommercialRepository $b2bRepo = null,
        ?CmsB2bCorporatePolicyService $b2bPolicy = null
    ) {
        $this->pdpRepo = $pdpRepo ?? new SqlCmsPdpAndComparisonRepository($pdo);
        $this->b2bRepo = $b2bRepo ?? new SqlCmsB2bCommercialRepository($pdo);
        $this->b2bPolicy = $b2bPolicy ?? new CmsB2bCorporatePolicyService($pdo, $this->b2bRepo);
    }

    /**
     * @param array{
     *     gross: float,
     *     net: float,
     *     tax_rate: float,
     *     locked_gross?: ?float,
     *     locked_net?: ?float
     * } $priceSpec
     * @param array<string, mixed> $attributesSnapshot
     * @return array{0: float, 1: float} [unitPriceGross, unitPriceNet]
     */
    public function resolveProductUnitPrices(
        int $productId,
        ?int $categoryId,
        int $quantity,
        array $priceSpec,
        ?int $userId = null,
        array $attributesSnapshot = []
    ): array {
        $isLocked = (string) ($attributesSnapshot['price_locked'] ?? '') === '1';
        $lockedGross = $priceSpec['locked_gross'] ?? null;
        $lockedNet = $priceSpec['locked_net'] ?? null;
        if ($isLocked && $lockedGross !== null && $lockedNet !== null) {
            return [round($lockedGross, 2), round($lockedNet, 2)];
        }

        $baseGross = $priceSpec['gross'];
        $baseNet = $priceSpec['net'];
        $taxRate = $priceSpec['tax_rate'];
        [$bestGross, $bestNet] = $this->applyVolumePriceTier(
            $productId,
            max(1, $quantity),
            $baseGross,
            $baseNet,
            $taxRate
        );

        $company = ($userId !== null && $userId > 0) ? $this->b2bRepo->fetchBuyerCompanyRow($userId) : null;
        if ($company !== null) {
            $contractNet = $this->b2bPolicy->resolveContractUnitPriceNet(
                $productId,
                $categoryId,
                (int) $company['id'],
                $baseNet
            );
            if ($contractNet < $bestNet) {
                $bestNet = round($contractNet, 2);
                $bestGross = round($bestNet * (1.0 + ($taxRate / 100.0)), 2);
            }
        }

        return [$bestGross, $bestNet];
    }

    /**
     * Validates submitted CPQ options against `cpq_schema_json` and normalizes file upload references.
     *
     * @param array<string, mixed> $submittedOptions
     * @return array<string, string>
     */
    public function validateAndNormalizeCpqOptions(int $productId, array $submittedOptions): array
    {
        $normalized = $this->sanitizeSubmittedCpqMap($submittedOptions);
        $rawSchema = $productId > 0 ? $this->pdpRepo->fetchProductCpqSchemaJson($productId) : '';
        if ($rawSchema === '') {
            return $normalized;
        }
        $this->assertRequiredCpqFields(JsonArrayHelper::decode($rawSchema), $normalized);

        return $normalized;
    }

    /**
     * @param array<string, mixed> $submittedOptions
     * @return array<string, string>
     */
    private function sanitizeSubmittedCpqMap(array $submittedOptions): array
    {
        $normalized = [];
        foreach ($submittedOptions as $k => $v) {
            $key = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $k) ?? '';
            $val = is_scalar($v) ? trim((string) $v) : '';
            if ($key !== '' && $val !== '') {
                $normalized[$key] = $this->normalizeCpqValue($val);
            }
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $schemaEntries
     * @param array<string, string>    $normalized
     */
    private function assertRequiredCpqFields(array $schemaEntries, array $normalized): void
    {
        foreach ($schemaEntries as $entry) {
            if (!is_array($entry) || empty($entry['required'])) {
                continue;
            }
            $code = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($entry['code'] ?? '')) ?? '';
            $label = trim((string) ($entry['label'] ?? $code));
            if ($code !== '' && ($normalized[$code] ?? '') === '') {
                throw new CmsCartException('Required customization field is missing: ' . $label);
            }
        }
    }

    /**
     * @return array{0: float, 1: float} [gross, net]
     */
    private function applyVolumePriceTier(
        int $productId,
        int $qty,
        float $baseGross,
        float $baseNet,
        float $taxRate
    ): array {
        $matched = null;
        foreach ($productId > 0 ? $this->pdpRepo->fetchVolumePriceTiers($productId) : [] as $tier) {
            if ($qty >= (int) ($tier['min_quantity'] ?? 0)) {
                $matched = $tier;
            }
        }
        if ($matched === null) {
            return [round($baseGross, 2), round($baseNet, 2)];
        }

        $multiplier = 1.0 + ($taxRate / 100.0);
        if ($matched['unit_price_gross'] !== null && (float) $matched['unit_price_gross'] > 0.0) {
            $gross = round((float) $matched['unit_price_gross'], 2);
            $net = ($matched['unit_price_net'] !== null && (float) $matched['unit_price_net'] > 0.0)
                ? round((float) $matched['unit_price_net'], 2)
                : round($gross / $multiplier, 2);

            return [$gross, $net];
        }

        $pct = (float) ($matched['discount_percent'] ?? 0.0);
        $resolvedNet = round($baseNet, 2);
        if ($matched['unit_price_net'] !== null && (float) $matched['unit_price_net'] > 0.0) {
            $resolvedNet = round((float) $matched['unit_price_net'], 2);
        } elseif ($pct > 0.0) {
            $resolvedNet = max(0.01, round($baseNet * (1.0 - ($pct / 100.0)), 2));
        }
        $resolvedGross = $resolvedNet !== round($baseNet, 2)
            ? round($resolvedNet * $multiplier, 2)
            : round($baseGross, 2);

        return [$resolvedGross, $resolvedNet];
    }

    private function normalizeCpqValue(string $value): string
    {
        if (preg_match('/^[a-f0-9]{64}:(.+)$/i', $value, $m) === 1) {
            return substr(basename(trim($m[1])), 0, 180);
        }
        if (preg_match('/^[a-f0-9]{64}$/i', $value) === 1) {
            return 'attachment-' . substr(strtolower($value), 0, 10);
        }

        return substr($value, 0, 255);
    }
}
