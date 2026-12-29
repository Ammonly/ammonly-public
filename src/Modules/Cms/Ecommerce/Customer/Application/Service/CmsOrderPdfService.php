<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\Pdf\Infrastructure\Driver\ChromiumRendererDriver;
use App\Modules\Panel\System\Pdf\Infrastructure\Driver\MinimalBinaryPdfFallbackDriver;
use App\Modules\Panel\System\Pdf\Infrastructure\Driver\PdfRendererDriverInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Exception\OrderNotFoundException;
use App\Modules\Cms\Ecommerce\Customer\Domain\Repository\CmsCustomerRepositoryInterface;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsTaxDeterminationService;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsTaxDiscountAllocator;
use App\Shared\Utils\JsonArrayHelper;
use RuntimeException;
use Twig\Environment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Service orchestrating PDF order generation (VAT Invoice, Proforma, Credit Note)
 * using Twig templates and Gotenberg / Chromium with binary `%PDF-1.4` fallback.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\Service
 */
final readonly class CmsOrderPdfService
{
    private const string DEFAULT_MARGIN = '0.4in';
    private PdfRendererDriverInterface $driver;

    /**
     * @param array<string, string> $sellerOverrides
     */
    public function __construct(
        private CmsCustomerRepositoryInterface $customerRepository,
        private Environment $twig,
        ?PdfRendererDriverInterface $driver = null,
        private array $sellerOverrides = [],
        private ?CmsConfigService $configService = null,
        private ?TranslatorInterface $translator = null
    ) {
        $this->driver = $driver ?? new ChromiumRendererDriver(new MinimalBinaryPdfFallbackDriver());
    }

    /**
     * Generates PDF binary stream for an order belonging to customer.
     *
     * @param int      $orderId    Target order ID.
     * @param int|null $customerId Optional customer ID to enforce Anti-IDOR ownership.
     * @return array{filename: string, content: string} Binary PDF payload and attachment filename.
     * @throws RuntimeException When order is not found or unauthorized.
     */
    public function generateOrderPdf(int $orderId, ?int $customerId = null): array
    {
        $order = $customerId !== null
            ? $this->customerRepository->getCustomerOrderById($customerId, $orderId)
            : $this->customerRepository->getOrderById($orderId);

        if ($order === null) {
            throw OrderNotFoundException::forOrder($orderId);
        }

        $billingAddress = JsonArrayHelper::decode((string) ($order['billing_address'] ?? '{}'));
        $shippingAddress = JsonArrayHelper::decode((string) ($order['shipping_address'] ?? '{}'));

        $vatId = strtoupper(trim((string) ($billingAddress['vat_id'] ?? '')));
        $country = strtoupper(trim((string) (
            $shippingAddress['country'] ?? $shippingAddress['country_code']
            ?? $billingAddress['country'] ?? $billingAddress['country_code'] ?? ''
        )));
        $sellerCountry = $this->resolveSellerCountry();
        $totalTax = round((float) ($order['total_tax'] ?? ($order['tax_total'] ?? 0.0)), 2);
        $totalGross = round((float) ($order['total_gross'] ?? 0.0), 2);
        [$isReverseCharge, $isExport, $legalNote] = $this->resolveCrossBorderTaxFlags(
            $order,
            $vatId,
            $country,
            $sellerCountry,
            $totalTax,
            $totalGross
        );

        $items = (array) ($order['items'] ?? []);
        $shipGross = round((float) ($order['shipping_cost_gross'] ?? 0.0), 2);
        $shipRate = $this->resolveShippingTaxRate(
            $order,
            $country,
            $sellerCountry,
            $items,
            $isReverseCharge || $isExport,
            $totalTax
        );
        $shipNet = ($shipRate > 0.0 && $shipGross > 0.0)
            ? round($shipGross / (1.0 + ($shipRate / 100.0)), 2)
            : $shipGross;
        $discountGross = round((float) ($order['discount_gross'] ?? ($billingAddress['discount_gross'] ?? 0.0)), 2);
        $couponCode = trim((string) ($order['coupon_code'] ?? ($billingAddress['coupon_code'] ?? '')));
        $taxSummaryRows = $this->buildMultiRateTaxSummary(
            $items,
            $shipGross,
            $shipNet,
            $shipRate,
            $isReverseCharge || $isExport,
            $discountGross
        );
        $docType = $this->resolveDocumentHeading($order);
        $digest = substr(hash('sha256', sprintf(
            '%s|%.2f|%s',
            (string) ($order['order_number'] ?? $orderId),
            $totalGross,
            (string) ($order['created_at'] ?? '')
        )), 0, 16);

        $html = $this->twig->render('cms/pdf/order_invoice.twig', [
            'order'             => $order,
            'items'             => $items,
            'buyer'             => array_merge($billingAddress, ['shipping' => $shippingAddress]),
            'is_reverse_charge' => $isReverseCharge,
            'legal_note'        => $legalNote,
            'shipping_net'      => $shipNet,
            'shipping_tax_rate' => $shipRate,
            'discount_gross'    => $discountGross,
            'coupon_code'       => $couponCode,
            'tax_summary_rows'  => $taxSummaryRows,
            'document_heading'  => $docType,
            'sha256_digest'     => strtoupper($digest),
            'seller'            => array_merge($this->resolveDefaultSeller(), $this->sellerOverrides),
        ]);

        $pdfBinary = $this->driver->renderPdf($html, [
            'title'        => $docType . ' ' . (string) ($order['order_number'] ?? $orderId),
            'paperWidth'   => '8.27in',
            'paperHeight'  => '11.69in',
            'marginTop'    => self::DEFAULT_MARGIN,
            'marginBottom' => self::DEFAULT_MARGIN,
            'marginLeft'   => self::DEFAULT_MARGIN,
            'marginRight'  => self::DEFAULT_MARGIN,
            'css_styles'   => CmsPdfPrintStylesheet::orderInvoiceCss(),
        ]);

        $rawPrefix = $this->translateKey('pdf_order_filename_prefix', 'Order');
        $safePrefix = preg_replace('/[^\w.-]+/', '_', trim($rawPrefix)) ?: 'Order';

        return [
            'filename' => sprintf('%s_%s.pdf', $safePrefix, (string) ($order['order_number'] ?? $orderId)),
            'content'  => $pdfBinary,
        ];
    }

    private function translateKey(string $key, string $fallback): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $translated = trim($this->translator->translate($key, [], 'cms'));

        return ($translated !== '' && $translated !== $key) ? $translated : $fallback;
    }

    /** @param array<string, mixed> $order */
    private function resolveDocumentHeading(array $order): string
    {
        $payStatus = strtolower(trim((string) ($order['payment_status'] ?? 'pending')));
        $ordStatus = strtolower(trim((string) ($order['status'] ?? 'new')));
        if ($payStatus === 'refunded' || in_array($ordStatus, ['returned', 'refunded'], true)) {
            return 'CREDIT NOTE';
        }

        return $payStatus === 'paid' ? 'VAT INVOICE' : 'PROFORMA INVOICE';
    }

    /**
     * @param array<string, mixed> $order
     * @param list<mixed>          $items
     */
    private function resolveShippingTaxRate(
        array $order,
        string $country,
        string $sellerCountry,
        array $items,
        bool $isZeroRate,
        float $totalTax
    ): float {
        if ($isZeroRate) {
            return 0.0;
        }
        if (isset($order['shipping_tax_rate']) && is_numeric($order['shipping_tax_rate'])) {
            return max(0.0, round((float) $order['shipping_tax_rate'], 2));
        }

        return $totalTax <= 0.0 ? 0.0 : $this->resolveInferredShippingTaxRate($country, $sellerCountry, $items);
    }

    /** @param list<mixed> $items */
    private function resolveInferredShippingTaxRate(string $country, string $sellerCountry, array $items): float
    {
        if ($country !== '' && ($sellerCountry === '' || $country !== $sellerCountry)) {
            $euRate = CmsTaxDeterminationService::resolveStandardEuVatRate($country);
            if ($this->configService?->euOssEnabled() === true || $this->itemsMatchRate($items, $euRate)) {
                return $euRate;
            }
        }

        return $this->resolveDominantItemTaxRate($items);
    }

    private function resolveSellerCountry(): string
    {
        $override = strtoupper(trim((string) ($this->sellerOverrides['country'] ?? '')));
        if ($override !== '') {
            return $override;
        }

        return strtoupper(trim((string) (
            $this->configService?->companyCountry() ?: ($this->configService?->defaultCountry() ?? '')
        )));
    }

    /**
     * @param array<string, mixed> $order
     * @return array{0: bool, 1: bool, 2: ?string}
     */
    private function resolveCrossBorderTaxFlags(
        array $order,
        string $vatId,
        string $country,
        string $sellerCountry,
        float $totalTax,
        float $totalGross
    ): array {
        $isDomestic = $sellerCountry !== ''
            && ($country === $sellerCountry || ($vatId !== '' && str_starts_with($vatId, $sellerCountry)));
        $isCrossBorder = $sellerCountry !== '' && $country !== '' && !$isDomestic;
        $isZeroB2b = $totalTax <= 0.0 && ($order['order_type'] ?? '') === 'b2b' && $vatId !== '';
        $isReverseCharge = ($vatId !== '' && $isCrossBorder) || $isZeroB2b;
        $isExport = !$isReverseCharge && $totalTax <= 0.0 && $totalGross > 0.0 && $isCrossBorder;
        $legalNote = null;
        if ($isReverseCharge) {
            $legalNote = 'Reverse charge';
        } elseif ($isExport) {
            $legalNote = 'Export of goods (0% VAT)';
        }

        return [$isReverseCharge, $isExport, $legalNote];
    }

    /** @param list<mixed> $items */
    private function resolveDominantItemTaxRate(array $items): float
    {
        $weights = [];
        foreach ($items as $raw) {
            if (!is_array($raw) || !isset($raw['tax_rate']) || !is_numeric($raw['tax_rate'])) {
                continue;
            }
            $rate = max(0.0, round((float) $raw['tax_rate'], 2));
            $key = sprintf('%.2f', $rate);
            $weight = max(0.01, (float) ($raw['total_gross'] ?? 1.0));
            $weights[$key] = ($weights[$key] ?? 0.0) + $weight;
        }
        if ($weights === []) {
            return 0.0;
        }
        arsort($weights);

        return (float) array_key_first($weights);
    }

    /** @param list<mixed> $items */
    private function itemsMatchRate(array $items, float $targetRate): bool
    {
        foreach ($items as $raw) {
            if (is_array($raw) && isset($raw['tax_rate']) && abs(((float) $raw['tax_rate']) - $targetRate) < 0.01) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private function resolveDefaultSeller(): array
    {
        return ($this->configService ?? new CmsConfigService())->toSellerPdfArray();
    }

    /**
     * @param list<mixed> $items
     * @return list<array{label: string, net: float, tax: float, gross: float}>
     */
    private function buildMultiRateTaxSummary(
        array $items,
        float $shipGross,
        float $shipNet,
        float $shipRate,
        bool $isZeroRate,
        float $discountGross
    ): array {
        $itemBuckets = [];
        foreach ($items as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $rate = $isZeroRate ? 0.0 : round((float) ($raw['tax_rate'] ?? 0.0), 2);
            $gross = round((float) ($raw['total_gross'] ?? 0.0), 2);
            $net = $rate > 0.0 ? round($gross / (1.0 + ($rate / 100.0)), 2) : $gross;
            $key = 'r_' . str_replace('.', '_', sprintf('%.2f', $rate));
            $itemBuckets[$key] ??= ['rate' => $rate, 'net' => 0.0, 'tax' => 0.0, 'gross' => 0.0];
            $itemBuckets[$key]['net'] = round($itemBuckets[$key]['net'] + $net, 2);
            $itemBuckets[$key]['tax'] = round($itemBuckets[$key]['tax'] + ($gross - $net), 2);
            $itemBuckets[$key]['gross'] = round($itemBuckets[$key]['gross'] + $gross, 2);
        }

        if ($discountGross > 0.0 && $itemBuckets !== []) {
            $itemBuckets = CmsTaxDiscountAllocator::allocateDiscountAcrossVatBuckets(
                $itemBuckets,
                $discountGross
            );
        }

        $baskets = [];
        foreach ($itemBuckets as $b) {
            $rKey = sprintf('%.2f', $b['rate']);
            $baskets[$rKey] = [
                'label' => $isZeroRate ? '0% (Tax Exempt)' : sprintf('%s%%', rtrim(rtrim($rKey, '0'), '.')),
                'net'   => $b['net'],
                'tax'   => $b['tax'],
                'gross' => $b['gross'],
            ];
        }

        if ($shipGross > 0.0) {
            $sKey = sprintf('%.2f', $shipRate);
            $baskets[$sKey] ??= [
                'label' => $isZeroRate ? '0% (Tax Exempt)' : sprintf('%s%%', rtrim(rtrim($sKey, '0'), '.')),
                'net'   => 0.0,
                'tax'   => 0.0,
                'gross' => 0.0,
            ];
            $baskets[$sKey]['net'] = round($baskets[$sKey]['net'] + $shipNet, 2);
            $baskets[$sKey]['tax'] = round($baskets[$sKey]['tax'] + ($shipGross - $shipNet), 2);
            $baskets[$sKey]['gross'] = round($baskets[$sKey]['gross'] + $shipGross, 2);
        }

        return array_values($baskets);
    }
}
