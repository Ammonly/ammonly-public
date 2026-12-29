<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Customer\Domain\Repository\{
    CmsCustomerRepositoryInterface,
    CmsOrderKsefInvoiceRepositoryInterface
};
use App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsOrderKsefInvoiceRepository;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsKsefFa3XmlGenerator;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsIntegrationConfigRepository;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use App\Shared\Utils\JsonArrayHelper;
use InvalidArgumentException;
use PDO;
use Twig\Markup;

/**
 * Orchestrates Polish KSeF FA(3) structured e-Invoice XML generation and synced KSeF reference
 * display for Customer Portal 2.0 order views when `ksef_v2` is active in `s_mod_integrations_records`.
 *
 * Never fabricates synthetic KSeF reference numbers; `ksef_reference_number` comes exclusively
 * from real KSeF invoice data synchronized onto the tier.
 */
final readonly class CmsOrderKsefService
{
    private SqlCmsIntegrationConfigRepository $integrationRepo;
    private CmsOrderKsefInvoiceRepositoryInterface $ksefInvoiceRepo;

    /**
     * @param array<string, string> $sellerOverrides
     */
    public function __construct(
        private CmsCustomerRepositoryInterface $customerRepository,
        private ?PDO $pdo = null,
        private ?CmsConfigService $configService = null,
        private CmsKsefFa3XmlGenerator $generator = new CmsKsefFa3XmlGenerator(),
        private array $sellerOverrides = [],
        ?SqlCmsIntegrationConfigRepository $integrationRepo = null,
        ?CmsOrderKsefInvoiceRepositoryInterface $ksefInvoiceRepo = null,
    ) {
        $this->integrationRepo = $integrationRepo ?? new SqlCmsIntegrationConfigRepository($pdo);
        $this->ksefInvoiceRepo = $ksefInvoiceRepo ?? new SqlCmsOrderKsefInvoiceRepository($pdo);
    }

    public function isKsefActive(): bool
    {
        return $this->integrationRepo->isDriverActive('ksef_v2');
    }

    /**
     * @param array<string, mixed>  $order
     * @param array<string, string> $seller
     * @return ?array{
     *     eligible: bool,
     *     is_issued: bool,
     *     ksef_reference_number: ?string,
     *     xml_url: string,
     *     verification_code: ?string,
     *     qr_svg: ?Markup
     * }
     */
    public function buildPortalKsefContext(array $order, array $seller = []): ?array
    {
        unset($seller);
        if (!$this->isKsefActive()) {
            return null;
        }
        $billing = JsonArrayHelper::decode((string) ($order['billing_address'] ?? '{}'));
        $orderType = (string) ($order['order_type'] ?? 'b2c');
        $vatId = trim((string) ($billing['vat_id'] ?? ''));
        $totalGross = (float) ($order['total_gross'] ?? 0.0);

        if (!CmsKsefFa3XmlGenerator::requiresStructuredFa3($orderType, $vatId, $totalGross)) {
            return null;
        }

        $orderId = (int) ($order['id'] ?? 0);
        $refNo = trim((string) ($order['ksef_reference_number'] ?? ''));
        if ($refNo === '' && $orderId > 0) {
            $refNo = $this->ksefInvoiceRepo->syncIssuedOrderKsefReference($orderId);
        }

        $verCode = $refNo !== '' ? 'KSEF-FA3:' . $refNo : null;

        return [
            'eligible'              => true,
            'is_issued'             => $refNo !== '',
            'ksef_reference_number' => $refNo !== '' ? $refNo : null,
            'xml_url'               => '/cms/account/orders/' . $orderId . '/ksef.xml',
            'verification_code'     => $verCode,
            'qr_svg'                => null,
        ];
    }

    /**
     * Generates a KSeF FA(3) XML document for an authenticated customer's order (Anti-IDOR enforced).
     *
     * @param array<string, string> $seller
     * @return ?array{filename: string, xml: string, sha256: string, ksef_reference_number: ?string}
     */
    public function generateCustomerOrderFa3Xml(int $orderId, int $customerId, array $seller = []): ?array
    {
        $order = $this->isKsefActive() ? $this->customerRepository->getCustomerOrderById($customerId, $orderId) : null;
        if ($order === null || !$this->isOrderEligibleForKsef($order)) {
            return null;
        }
        $billing = JsonArrayHelper::decode((string) ($order['billing_address'] ?? '{}'));
        $vatId = trim((string) ($billing['vat_id'] ?? ''));
        $orderType = (string) ($order['order_type'] ?? 'b2c');
        if (!CmsKsefFa3XmlGenerator::requiresStructuredFa3($orderType, $vatId, (float) ($order['total_gross'] ?? 0))) {
            return null;
        }

        $items = array_values(array_filter((array) ($order['items'] ?? []), 'is_array'));
        $resolvedSeller = $this->resolveValidatedSellerMetadata($seller);
        $orderIdVal = (int) ($order['id'] ?? $orderId);
        $syncedInvoice = $this->ksefInvoiceRepo->findSyncedInvoiceMetadata($orderIdVal);
        if ($syncedInvoice['invoice_number'] !== '') {
            $order['invoice_number'] = $syncedInvoice['invoice_number'];
        }
        if ($syncedInvoice['ksef_number'] !== '' && empty($order['ksef_reference_number'])) {
            $order['ksef_reference_number'] = $syncedInvoice['ksef_number'];
        }
        $generated = $this->generator->generateFa3Xml($order, $items, $resolvedSeller, $billing);
        $ctx = $this->buildPortalKsefContext($order, $resolvedSeller);
        $rawDocToken = $syncedInvoice['invoice_number'] !== ''
            ? $syncedInvoice['invoice_number']
            : ('DRAFT_' . (string) ($order['order_number'] ?? $orderId));
        $safeDocToken = preg_replace('/[^A-Za-z0-9_-]/', '_', $rawDocToken) ?: 'DRAFT';

        return [
            'filename'              => sprintf('KSeF_FA3_%s.xml', $safeDocToken),
            'xml'                   => $generated['xml'],
            'sha256'                => $generated['sha256'],
            'ksef_reference_number' => $ctx['ksef_reference_number'] ?? null,
        ];
    }

    /** @param array<string, mixed> $order */
    private function isOrderEligibleForKsef(array $order): bool
    {
        $status = strtolower(trim((string) ($order['status'] ?? '')));
        $payStatus = strtolower(trim((string) ($order['payment_status'] ?? '')));
        $payMethod = strtolower(trim((string) ($order['payment_method'] ?? '')));
        $isDeferred = in_array($payMethod, ['deferred_invoice', 'b2b_deferred', 'trade_credit'], true);

        return $status !== 'cancelled' && ($payStatus === 'paid' || $isDeferred);
    }

    /**
     * @param array<string, string> $seller
     * @return array<string, string>
     */
    private function resolveValidatedSellerMetadata(array $seller = []): array
    {
        $resolved = array_merge($this->resolveSellerMetadata(), $this->sellerOverrides, $seller);
        $rawTaxId = trim((string) ($resolved['vat_id'] ?? $resolved['tax_id'] ?? ''));
        if (!CmsKsefFa3XmlGenerator::isValidPolishNip($rawTaxId)) {
            throw new InvalidArgumentException(
                'Valid Polish seller tax ID (NIP) is not configured in storefront settings (shop.company_tax_id).'
            );
        }
        $resolved['vat_id'] = $rawTaxId;

        return $resolved;
    }

    /** @return array<string, string> */
    private function resolveSellerMetadata(): array
    {
        if ($this->configService !== null) {
            return $this->configService->toSellerPdfArray();
        }
        $cfg = ($this->pdo !== null && $this->ksefInvoiceRepo->hasStorefrontSettingsTable())
            ? new CmsConfigService(new SqlCmsLayoutRepository($this->pdo))
            : new CmsConfigService();

        return $cfg->toSellerPdfArray();
    }
}
