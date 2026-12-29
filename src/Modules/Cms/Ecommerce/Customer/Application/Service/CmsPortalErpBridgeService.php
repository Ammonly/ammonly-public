<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsInputSanitizer;
use App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsPortalErpRepository;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsCheckoutLogisticsRepository;

/**
 * Customer Portal 2.0 ERP Bridge:
 * - Accurate customer order counter & Smart 1-Click Reorder (checking live boolean availability)
 * - `#99 Digitals` instant licenses & digital downloads unlocked once `payment_status === 'paid'`
 * - `#92 SoldItems` customer devices, serial numbers, and warranty expiry dates (`s_mod_sold_items_records`)
 * - `#51 Contracts` SLA hours & `#75 Projects` milestones (`s_mod_contracts_records`, `s_mod_projects_records`)
 * - `#84 Calendar` service appointment slot booking (`s_mod_calendar_appointments_records` + `s_core_sync_outbox`)
 */
final readonly class CmsPortalErpBridgeService
{
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';
    private PDO $pdo;
    private SqlCmsPortalErpRepository $repository;
    private CmsConfigService $configService;

    public function __construct(
        PDO $pdo,
        ?SqlCmsPortalErpRepository $repository = null,
        private ?CmsSyncOutboxService $outboxService = null,
        ?CmsConfigService $configService = null
    ) {
        $this->pdo = $pdo;
        $this->repository = $repository ?? new SqlCmsPortalErpRepository($pdo);
        $this->configService = $configService ?? new CmsConfigService(new SqlCmsLayoutRepository($pdo));
    }

    public function countCustomerOrders(int $customerId): int
    {
        return $this->repository->countCustomerOrders($customerId);
    }

    public function cancelUnpaidCustomerOrder(int $orderId, int $customerId): bool
    {
        $cancelled = $this->repository->cancelUnpaidCustomerOrder($orderId, $customerId);
        if ($cancelled) {
            $this->outboxService?->enqueueImmediateSync('cms_order', $orderId, 'cancel');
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
        CmsCartService $cartService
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
        return (new SqlCmsCheckoutLogisticsRepository($pdo))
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
        $companyId = $this->repository->fetchCustomerCompanyId($customerId);
        $orderIds = $this->repository->fetchCustomerOrderIds($customerId);
        if ($companyId === null && $orderIds === []) {
            return [];
        }

        return $this->repository->fetchSoldItemsByScope($companyId, $orderIds);
    }

    /**
     * Lists active `#51 Contracts` SLA hour budgets and `#75 Projects` implementation milestones.
     *
     * @return array{contracts: list<array<string, mixed>>, projects: list<array<string, mixed>>}
     */
    public function listSlaContractsAndProjects(int $customerId): array
    {
        $companyId = $this->repository->fetchCustomerCompanyId($customerId);
        if ($companyId === null) {
            return ['contracts' => [], 'projects' => []];
        }
        $contracts = $this->repository->fetchCompanyContracts($companyId);
        $contractIds = array_map(static fn(array $r): int => (int) $r['id'], $contracts);
        $projects = $this->repository->fetchProjectsByContractIds($contractIds);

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
        $cleanSubject = CmsInputSanitizer::sanitizeText($subject, 180);
        if ($cleanSubject === '') {
            throw new InvalidArgumentException('Appointment subject is required.');
        }
        $start = new DateTimeImmutable($slotStartIso);
        $now = new DateTimeImmutable();
        if ($start <= $now->modify('-5 minutes')) {
            throw new InvalidArgumentException('Appointment slot must be in the future.');
        }
        $companyId = $this->repository->fetchCustomerCompanyId($customerId);
        if (!$isCheckoutHold) {
            $this->assertSelfServiceBookingPermitted($customerId, $companyId, $start, $now);
        }
        $end = $start->modify(sprintf('+%d minutes', max(15, min(240, $durationMinutes))));
        $startStr = $start->format(self::SQL_DATETIME_FORMAT);
        $endStr = $end->format(self::SQL_DATETIME_FORMAT);

        $uid = 'cms-portal-' . $customerId . '-' . bin2hex(random_bytes(6));
        $holdMins = $this->configService->calendarCheckoutHoldMinutes();
        $holdExpires = $isCheckoutHold
            ? (new DateTimeImmutable(sprintf('+%d minutes', $holdMins)))->format(self::SQL_DATETIME_FORMAT)
            : null;

        $apptId = $this->repository->bookServiceAppointmentAtomic($startStr, $endStr, [
            ':uid'    => $uid,
            ':cust'   => $customerId,
            ':scid'   => $companyId,
            ':oid'    => $orderId,
            ':sid'    => $serviceId,
            ':subj'   => $cleanSubject,
            ':desc'   => 'Customer Portal appointment by cms_user:' . $customerId,
            ':st'     => $startStr,
            ':en'     => $endStr,
            ':status' => $isCheckoutHold ? 'hold' : 'planned',
            ':hold'   => $holdExpires,
        ]);
        if ($apptId === null) {
            throw new InvalidArgumentException('Selected time slot is already reserved.');
        }

        $this->outboxService?->enqueueImmediateSync('cms_appointment', $apptId, 'create');

        return $apptId;
    }

    /** @return list<array<string, mixed>> */
    public function listUpcomingAppointments(int $customerId): array
    {
        return $this->repository->fetchUpcomingAppointments($customerId);
    }

    private function assertSelfServiceBookingPermitted(
        int $customerId,
        ?int $companyId,
        DateTimeImmutable $start,
        DateTimeImmutable $now
    ): void {
        $pfx = CmsTierContext::prefix();
        if (!RuntimeSettingResolver::getBool('cms.appointments_booking_enabled', $this->pdo, $pfx, false)) {
            throw new InvalidArgumentException('Self-service appointment booking is currently disabled.');
        }
        if (!$this->repository->isCustomerEmailVerified($customerId)) {
            throw new InvalidArgumentException('Verified customer e-mail is required to book an appointment.');
        }
        $horizonDays = max(1, min(730, (int) RuntimeSettingResolver::getFloat(
            'cms.appointments_max_horizon_days',
            $this->pdo,
            $pfx,
            60.0
        )));
        if ($start > $now->modify('+' . $horizonDays . ' days')) {
            throw new InvalidArgumentException('Appointment date exceeds the allowed booking horizon.');
        }
        $mode = strtolower(trim(RuntimeSettingResolver::getString(
            'cms.appointments_eligibility_mode',
            $this->pdo,
            $pfx,
            'active_contract_or_order'
        )));
        if ($mode !== 'verified_customer') {
            $hasContract = $companyId !== null && $this->repository->fetchCompanyContracts($companyId) !== [];
            if (!$hasContract && !$this->repository->hasPaidCustomerOrder($customerId)) {
                throw new InvalidArgumentException(
                    'An active SLA contract or paid order is required to book a service appointment.'
                );
            }
        }
        $maxActive = max(1, min(100, (int) RuntimeSettingResolver::getFloat(
            'cms.appointments_max_active_per_customer',
            $this->pdo,
            $pfx,
            3.0
        )));
        $activeCount = $this->repository->countActiveFutureAppointments(
            $customerId,
            $now->format(self::SQL_DATETIME_FORMAT)
        );
        if ($activeCount >= $maxActive) {
            throw new InvalidArgumentException('Maximum active service appointments limit reached.');
        }
    }

    /** @param array<string, mixed> $row */
    private function tryAddReorderItem(
        array $row,
        string $sessionToken,
        int $customerId,
        CmsCartService $cartService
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
            error_log('[CmsPortalErpBridgeService] Reorder skipped unavailable item: ' . $e->getMessage());
        }
    }
}
