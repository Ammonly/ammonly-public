<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use App\Modules\Shop\Customer\Domain\Repository\ShopCustomerRepositoryInterface;
use App\Modules\Shop\Infrastructure\Repository\SqlShopIntegrationConfigRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use App\Modules\Shop\Tax\Application\Service\ShopKsefFa3XmlGenerator;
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
final readonly class ShopOrderKsefService
{
    private SqlShopIntegrationConfigRepository $integrationRepo;

    /**
     * @param array<string, string> $sellerOverrides
     */
    public function __construct(
        private ShopCustomerRepositoryInterface $customerRepository,
        private ?PDO $pdo = null,
        private ?StorefrontConfigService $configService = null,
        private ShopKsefFa3XmlGenerator $generator = new ShopKsefFa3XmlGenerator(),
        private array $sellerOverrides = [],
        ?SqlShopIntegrationConfigRepository $integrationRepo = null
    ) {
        $this->integrationRepo = $integrationRepo ?? new SqlShopIntegrationConfigRepository($pdo);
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

        if (!ShopKsefFa3XmlGenerator::requiresStructuredFa3($orderType, $vatId, $totalGross)) {
            return null;
        }

        $orderId = (int) ($order['id'] ?? 0);
        $refNo = trim((string) ($order['ksef_reference_number'] ?? ''));
        if ($refNo === '' && $orderId > 0) {
            $refNo = $this->syncIssuedReferenceNumber($orderId);
        }

        $verCode = $refNo !== '' ? 'KSEF-FA3:' . $refNo : null;

        return [
            'eligible'              => true,
            'is_issued'             => $refNo !== '',
            'ksef_reference_number' => $refNo !== '' ? $refNo : null,
            'xml_url'               => '/shop/account/orders/' . $orderId . '/ksef.xml',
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
        if (!ShopKsefFa3XmlGenerator::requiresStructuredFa3($orderType, $vatId, (float) ($order['total_gross'] ?? 0))) {
            return null;
        }

        $items = array_values(array_filter((array) ($order['items'] ?? []), 'is_array'));
        $resolvedSeller = $this->resolveValidatedSellerMetadata($seller);
        $orderIdVal = (int) ($order['id'] ?? $orderId);
        $syncedInvoice = $this->findSyncedInvoiceMetadata($orderIdVal);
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

    private function syncIssuedReferenceNumber(int $orderId): string
    {
        $syncedKsef = $this->findSyncedInvoiceKsefNumber($orderId);
        if ($syncedKsef !== '' && $this->pdo !== null) {
            (new SqlShopCheckoutLogisticsRepository($this->pdo))->assignKsefReferenceNumberIfEmpty(
                $orderId,
                $syncedKsef
            );
        }

        return $syncedKsef;
    }

    private function findSyncedInvoiceKsefNumber(int $orderId): string
    {
        return $this->findSyncedInvoiceMetadata($orderId)['ksef_number'];
    }

    /**
     * @return array{ksef_number: string, invoice_number: string}
     */
    private function findSyncedInvoiceMetadata(int $orderId): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $invTable = AppTier::shop()->moduleTable('invoices');
        $columns = ($this->pdo !== null && $orderId > 0)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $invTable)
            : [];
        if ($this->pdo === null || $columns === []) {
            return ['ksef_number' => '', 'invoice_number' => ''];
        }
        $hasInvNo = isset($columns['invoice_number']) || in_array('invoice_number', $columns, true);
        $selectCols = $hasInvNo ? '`ksef_number`, `invoice_number`' : '`ksef_number`';
        $stmt = $this->pdo->prepare(
            "SELECT {$selectCols} FROM `{$shopPrefix}mod_invoices_records` "
            . 'WHERE `order_id` = :oid AND COALESCE(`special_access`, 1) = 1 ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([':oid' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['ksef_number' => '', 'invoice_number' => ''];
        }

        return [
            'ksef_number'    => trim((string) ($row['ksef_number'] ?? '')),
            'invoice_number' => trim((string) ($row['invoice_number'] ?? '')),
        ];
    }

    /**
     * @param array<string, string> $seller
     * @return array<string, string>
     */
    private function resolveValidatedSellerMetadata(array $seller = []): array
    {
        $resolved = array_merge($this->resolveSellerMetadata(), $this->sellerOverrides, $seller);
        $rawTaxId = trim((string) ($resolved['vat_id'] ?? $resolved['tax_id'] ?? ''));
        if (!ShopKsefFa3XmlGenerator::isValidPolishNip($rawTaxId)) {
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
        $hasSettings = $this->pdo !== null
            && SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::shop()->coreTable('settings_records')) !== [];
        $cfg = $hasSettings
            ? new StorefrontConfigService(new SqlStorefrontLayoutRepository($this->pdo))
            : new StorefrontConfigService();

        return $cfg->toSellerPdfArray();
    }
}
