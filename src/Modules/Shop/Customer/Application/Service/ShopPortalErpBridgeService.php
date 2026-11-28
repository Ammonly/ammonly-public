<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Application\Service\StorefrontControlPlaneRelay;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Checkout\Application\Service\ShopInputSanitizer;
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopPortalErpRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Customer Portal 2.0 ERP Bridge:
 * - Accurate customer order counter & Smart 1-Click Reorder (checking live boolean availability)
 * - `#99 Digitals` instant licenses & digital downloads unlocked once `payment_status === 'paid'`
 * - `#92 SoldItems` customer devices, serial numbers, and warranty expiry dates (`s_mod_sold_items_records`)
 * - `#51 Contracts` SLA hours & `#75 Projects` milestones (`s_mod_contracts_records`, `s_mod_projects_records`)
 * - `#84 Calendar` service appointment slot booking (`s_mod_calendar_appointments_records` + Control Plane lock)
 */
final readonly class ShopPortalErpBridgeService
{
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';
    private SqlShopPortalErpRepository $repository;
    private StorefrontConfigService $configService;

    public function __construct(
        PDO $pdo,
        ?SqlShopPortalErpRepository $repository = null,
        private ?ShopSyncOutboxService $outboxService = null,
        private ?StorefrontControlPlaneRelay $relay = null,
        ?StorefrontConfigService $configService = null
    ) {
        $this->repository = $repository ?? new SqlShopPortalErpRepository($pdo);
        $this->configService = $configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
    }

    public function countCustomerOrders(int $customerId): int
    {
        return $this->repository->countCustomerOrders($customerId);
    }

    public function cancelUnpaidCustomerOrder(int $orderId, int $customerId): bool
    {
        $cancelled = $this->repository->cancelUnpaidCustomerOrder($orderId, $customerId);
        if ($cancelled) {
            $this->outboxService?->enqueueImmediateSync('shop_order', $orderId, 'cancel');
        }

        return $cancelled;
    }

    /**
     * Smart 1-Click Reorder: copies items from a previous customer order into Cart if currently available for sale.
     */
    public function reorderIntoCart(
        int $orderId,
        int $customerId,
        string $sessionToken,
        ShopCartService $cartService
    ): Cart {
        if ($orderId <= 0 || $customerId <= 0) {
            throw new InvalidArgumentException('Invalid order or customer identifier.');
        }
        if (!$this->repository->hasCustomerOrder($orderId, $customerId)) {
            throw new InvalidArgumentException('Order not found.');
        }
        foreach ($this->repository->fetchReorderItems($orderId) as $row) {
            $this->tryAddReorderItem($row, $sessionToken, $customerId, $cartService);
        }

        return $cartService->getOrCreateCart($sessionToken, $customerId);
    }

    /**
     * Lists `#99 Digitals` licenses & downloads strictly unlocked for `payment_status = 'paid'` orders.
     *
     * @return list<array<string, mixed>>
     */
    public function listDigitalDeliveries(int $customerId): array
    {
        return $this->repository->fetchPaidDigitalDeliveries($customerId);
    }

    /**
     * Provisions `#99 Digitals` (`s_mod_digital_deliveries_records`) for paid orders containing digital/service items.
     */
    public function provisionPaidOrderDigitalDeliveries(int $orderId, PDO $pdo): int
    {
        return (new \App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository($pdo))
            ->provisionDigitalDeliveriesForPaidOrder($orderId);
    }

    /**
     * Lists `#92 SoldItems` devices, serial numbers, and warranty expiry dates for the customer.
     *
     * @return list<array<string, mixed>>
     */
    public function listCustomerAssetsAndWarranties(int $customerId): array
    {
        if ($customerId <= 0) {
            return [];
        }
        [$shopCompanyId, $crmCompanyId] = $this->repository->fetchCustomerCompanyPair($customerId);
        [$shopOrderIds, $crmOrderIds] = $this->repository->fetchCustomerOrderIdPairs($customerId);
        if ($shopCompanyId === null && $crmCompanyId === null && $shopOrderIds === [] && $crmOrderIds === []) {
            return [];
        }

        return $this->repository->fetchSoldItemsByScope($crmCompanyId, $crmOrderIds, $shopCompanyId, $shopOrderIds);
    }

    /**
     * Lists active `#51 Contracts` SLA hour budgets and `#75 Projects` implementation milestones.
     *
     * @return array{contracts: list<array<string, mixed>>, projects: list<array<string, mixed>>}
     */
    public function listSlaContractsAndProjects(int $customerId): array
    {
        [$shopCompanyId, $crmCompanyId] = $this->repository->fetchCustomerCompanyPair($customerId);
        if ($shopCompanyId === null && $crmCompanyId === null) {
            return ['contracts' => [], 'projects' => []];
        }
        $contracts = $this->repository->fetchCompanyContracts($crmCompanyId, $shopCompanyId);
        $shopContractIds = array_map(static fn(array $r): int => (int) $r['id'], $contracts);
        $crmContractIds = array_values(array_filter(array_map(
            static fn(array $r): int => (int) ($r['crm_contract_id'] ?? 0),
            $contracts
        )));
        $projects = $this->repository->fetchProjectsByContractIds($shopContractIds, $crmContractIds);

        return ['contracts' => $contracts, 'projects' => $projects];
    }

    /**
     * Books a service implementation slot in `#84 Calendar` (`s_mod_calendar_appointments_records`)
     * with local overlap check + immediate Control Plane CRM slot lock when configured.
     */
    public function bookServiceAppointment(
        int $customerId,
        string $subject,
        string $slotStartIso,
        int $durationMinutes = 60,
        ?int $orderId = null,
        ?int $serviceId = null,
        bool $isCheckoutHold = false
    ): int {
        if ($customerId <= 0 || !$this->repository->isCalendarTableAvailable()) {
            throw new InvalidArgumentException('Calendar booking is unavailable.');
        }
        $cleanSubject = ShopInputSanitizer::sanitizeText($subject, 180);
        if ($cleanSubject === '') {
            throw new InvalidArgumentException('Appointment subject is required.');
        }
        $start = new DateTimeImmutable($slotStartIso);
        if ($start <= new DateTimeImmutable('-5 minutes')) {
            throw new InvalidArgumentException('Appointment slot must be in the future.');
        }
        $end = $start->modify(sprintf('+%d minutes', max(15, min(240, $durationMinutes))));
        $startStr = $start->format(self::SQL_DATETIME_FORMAT);
        $endStr = $end->format(self::SQL_DATETIME_FORMAT);

        [$shopCompanyId, $crmCompanyId] = $this->repository->fetchCustomerCompanyPair($customerId);
        $uid = 'shop-portal-' . $customerId . '-' . bin2hex(random_bytes(6));
        $holdMins = $this->configService->calendarCheckoutHoldMinutes();
        $holdExpires = $isCheckoutHold
            ? (new DateTimeImmutable(sprintf('+%d minutes', $holdMins)))->format(self::SQL_DATETIME_FORMAT)
            : null;

        $apptId = $this->repository->bookServiceAppointmentAtomic($startStr, $endStr, [
            ':uid'    => $uid,
            ':cust'   => $customerId,
            ':scid'   => $shopCompanyId,
            ':ccid'   => $crmCompanyId,
            ':oid'    => $orderId,
            ':sid'    => $serviceId,
            ':subj'   => $cleanSubject,
            ':desc'   => 'Customer Portal appointment by shop_user:' . $customerId,
            ':st'     => $startStr,
            ':en'     => $endStr,
            ':status' => $isCheckoutHold ? 'hold' : 'planned',
            ':hold'   => $holdExpires,
        ]);
        if ($apptId === null) {
            throw new InvalidArgumentException('Selected time slot is already reserved.');
        }

        if ($this->relay !== null && $this->relay->isConfigured()) {
            $relayed = $this->relay->relayRecordSync('shop', 'shop_appointments', $apptId, 'create');
            if (is_array($relayed) && ($relayed['status'] ?? '') === 'conflict') {
                $this->repository->cancelServiceAppointment($apptId);
                throw new InvalidArgumentException('Selected time slot is already reserved.');
            }
        }
        $this->outboxService?->enqueueImmediateSync('shop_appointment', $apptId, 'create');

        return $apptId;
    }

    /** @return list<array<string, mixed>> */
    public function listUpcomingAppointments(int $customerId): array
    {
        return $this->repository->fetchUpcomingAppointments($customerId);
    }

    /** @param array<string, mixed> $row */
    private function tryAddReorderItem(
        array $row,
        string $sessionToken,
        int $customerId,
        ShopCartService $cartService
    ): void {
        $type = (string) ($row['item_type'] ?? 'product');
        $targetId = $type === 'service' ? (int) ($row['service_id'] ?? 0) : (int) ($row['product_id'] ?? 0);
        $variantId = isset($row['variant_id']) ? (int) $row['variant_id'] : null;
        $qty = max(1, (int) ($row['quantity'] ?? 1));
        if ($targetId <= 0) {
            return;
        }
        try {
            $cartService->addItem($sessionToken, $customerId, $type, $targetId, $variantId, $qty);
        } catch (\RuntimeException | InvalidArgumentException $e) {
            error_log('[ShopPortalErpBridgeService] Reorder skipped unavailable item: ' . $e->getMessage());
        }
    }
}
