<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopOrderCrmSyncService;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Modules\Shop\Checkout\Application\DTO\ShopCrmOrderPayloadDto;
use PDO;

/**
 * Service synchronizing storefront orders, companies, and contacts with CRM via `ShopOrderCrmSyncService`
 * and queuing cross-tier fulfillment/sold-items replication through `ShopSyncOutboxService` (`s_core_sync_outbox`).
 *
 * @package App\Modules\Shop\Checkout\Application\Service
 */
final readonly class ShopCrmOrderSyncService
{
    private ShopOrderCrmSyncService $orderSync;
    private ShopSyncOutboxService $outboxService;

    public function __construct(
        PDO $pdo,
        ?ShopOrderCrmSyncService $orderSync = null,
        ?ShopSyncOutboxService $outboxService = null
    ) {
        $this->orderSync = $orderSync ?? ShopOrderCrmSyncService::createFromPdo($pdo);
        $this->outboxService = $outboxService ?? new ShopSyncOutboxService(
            new SqlShopSyncOutboxRepository($pdo),
            null,
            $pdo
        );
    }

    /**
     * Resolves existing CRM company by tax identifier, or creates a new active CRM company.
     *
     * @param array<string, mixed> $cleanData
     */
    public function resolveOrCreateCrmCompany(string $name, string $vatId, array $cleanData): ?int
    {
        return $this->orderSync->getRepository()->resolveOrCreateCrmCompany($name, $vatId, $cleanData);
    }

    /**
     * Resolves existing CRM contact by normalized email or creates a new contact linked via relation table.
     *
     * @param array<string, mixed> $cleanData
     */
    public function resolveOrCreateCrmContact(
        string $first,
        string $last,
        string $email,
        ?string $phone,
        ?int $crmCompanyId,
        array $cleanData
    ): ?int {
        return $this->orderSync->getRepository()->resolveOrCreateCrmContact(
            $first,
            $last,
            $email,
            $phone,
            $crmCompanyId,
            $cleanData
        );
    }

    /**
     * Synchronizes storefront order header/items via `ShopOrderCrmSyncService` and enqueues Shop outbox event.
     */
    public function syncOrderToCrm(ShopCrmOrderPayloadDto $dto): ?int
    {
        if ($dto->shopOrderId > 0) {
            $payloadDigest = hash(
                'sha256',
                sprintf('%s|%.2f|%d', $dto->orderNumber, $dto->grandTotal, count($dto->fallbackItems))
            );
            $this->outboxService->enqueueImmediateSync('shop_order', $dto->shopOrderId, 'create', $payloadDigest);
        }

        return $this->orderSync->syncOrderPayloadToCrm([
            'shop_order_id'       => $dto->shopOrderId,
            'order_number'        => $dto->orderNumber,
            'crm_company_id'      => $dto->crmCompanyId,
            'crm_contact_id'      => $dto->crmContactId,
            'subtotal'            => $dto->subtotal,
            'tax_total'           => $dto->taxTotal,
            'discount_total'      => $dto->discountTotal,
            'grand_total'         => $dto->grandTotal,
            'currency'            => $dto->currency,
            'customer_note'       => $dto->customerNote,
            'shipping_method'     => $dto->shippingMethod,
            'shipping_cost_gross' => $dto->shippingCostGross,
            'shipping_tax_rate'   => $dto->shippingTaxRate,
            'payment_method'      => $dto->paymentMethod,
        ], $dto->fallbackItems);
    }
}
